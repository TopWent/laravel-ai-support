package main

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"time"

	"golang.org/x/sync/errgroup"
)

type worker struct {
	store    *store
	embedder *embedder

	articlesPerRound int
	textsPerBatch    int
	batchesInFlight  int
	pollEvery        time.Duration
	retryAfter       time.Duration
}

func newWorker(s *store, e *embedder) *worker {
	return &worker{
		store:            s,
		embedder:         e,
		articlesPerRound: 64,
		textsPerBatch:    32,
		batchesInFlight:  4,
		pollEvery:        10 * time.Second,
		retryAfter:       15 * time.Second,
	}
}

func (w *worker) run(ctx context.Context) error {
	conn, err := w.store.pool.Acquire(ctx)
	if err != nil {
		return err
	}
	defer conn.Release()
	if _, err := conn.Exec(ctx, "LISTEN article_ingestions"); err != nil {
		return err
	}
	slog.Info("waiting for articles")

	for {
		for {
			n, err := w.round(ctx)
			if err != nil {
				return err
			}
			if n == 0 {
				break
			}
		}
		waitCtx, cancel := context.WithTimeout(ctx, w.pollEvery)
		_, err := conn.Conn().WaitForNotification(waitCtx)
		cancel()
		if ctx.Err() != nil {
			return ctx.Err()
		}
		if err != nil && !errors.Is(err, context.DeadlineExceeded) {
			return fmt.Errorf("listen for changes: %w", err)
		}
	}
}

func (w *worker) round(ctx context.Context) (int, error) {
	start := time.Now()
	articles, err := w.store.claim(ctx, w.articlesPerRound)
	if err != nil {
		return 0, fmt.Errorf("claim articles: %w", err)
	}
	if len(articles) == 0 {
		return 0, nil
	}

	var chunks []embeddedChunk
	ends := make([]int, len(articles))
	for i, a := range articles {
		for _, c := range split(a.Title, a.Body) {
			chunks = append(chunks, embeddedChunk{chunk: c})
		}
		ends[i] = len(chunks)
	}
	failures := w.embed(ctx, chunks)

	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 10*time.Second)
	defer cancel()
	indexed, begin := 0, 0
	for i, a := range articles {
		end := ends[i]
		if cause := first(failures[begin:end]); cause != nil {
			slog.Warn("article not indexed", "article", a.ID, "error", cause)
			err = w.store.postpone(ctx, a, w.retryAfter, cause)
		} else {
			var saved bool
			if saved, err = w.store.save(ctx, a, chunks[begin:end]); saved {
				indexed++
			}
		}
		if err != nil {
			return 0, err
		}
		begin = end
	}
	slog.Info("indexed", "articles", indexed, "of", len(articles), "chunks", len(chunks), "took", time.Since(start).Round(time.Millisecond))
	return len(articles), nil
}

func (w *worker) embed(ctx context.Context, chunks []embeddedChunk) []error {
	failures := make([]error, len(chunks))
	var group errgroup.Group
	group.SetLimit(w.batchesInFlight)
	for begin := 0; begin < len(chunks); begin += w.textsPerBatch {
		end := min(begin+w.textsPerBatch, len(chunks))
		group.Go(func() error {
			w.embedBatch(ctx, chunks[begin:end], failures[begin:end])
			return nil
		})
	}
	_ = group.Wait()
	return failures
}

func (w *worker) embedBatch(ctx context.Context, chunks []embeddedChunk, failures []error) {
	texts := make([]string, len(chunks))
	for i, c := range chunks {
		texts[i] = c.text()
	}
	vectors, err := w.embedder.embed(ctx, texts)
	if errors.Is(err, errRejected) && len(chunks) > 1 {
		half := len(chunks) / 2
		w.embedBatch(ctx, chunks[:half], failures[:half])
		w.embedBatch(ctx, chunks[half:], failures[half:])
		return
	}
	for i := range chunks {
		if err != nil {
			failures[i] = err
		} else {
			chunks[i].vector = vectors[i]
		}
	}
}

func first(errs []error) error {
	for _, err := range errs {
		if err != nil {
			return err
		}
	}
	return nil
}
