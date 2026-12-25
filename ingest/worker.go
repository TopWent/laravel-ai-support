package main

import (
	"cmp"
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
	embedFor         time.Duration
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
		embedFor:         lease - 30*time.Second,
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
	embedCtx, cancel := context.WithTimeout(ctx, w.embedFor)
	failures := w.embed(embedCtx, chunks)
	cancel()

	stopping := ctx.Err() != nil
	ctx = context.WithoutCancel(ctx)
	indexed, begin := 0, 0
	for i, a := range articles {
		end := ends[i]
		saved, cause := false, cmp.Or(failures[begin:end]...)
		if cause == nil {
			saved, cause = w.store.save(ctx, a, chunks[begin:end])
		}
		didNotFit := indexed > 0 && errors.Is(cause, context.DeadlineExceeded)
		switch {
		case saved:
			indexed++
		case cause != nil && (stopping || didNotFit):
			err = w.store.release(ctx, a)
		case cause != nil:
			slog.Warn("article not indexed", "article", a.ID, "error", cause)
			delay := w.retryAfter
			if errors.Is(cause, errRejected) {
				delay = time.Hour
			}
			err = w.store.postpone(ctx, a, delay, cause)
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
