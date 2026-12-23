package main

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"math/rand/v2"
	"net/http"
	"strconv"
	"strings"
	"sync"
	"time"
)

const embedAttempts = 6

var errRejected = errors.New("the embedding model rejected the text")

type embedder struct {
	url       string
	http      *http.Client
	baseDelay time.Duration

	mu       sync.Mutex
	resumeAt time.Time
}

func newEmbedder(url string) *embedder {
	return &embedder{
		url:       strings.TrimRight(url, "/") + "/v1/embeddings",
		http:      &http.Client{Timeout: 60 * time.Second},
		baseDelay: 500 * time.Millisecond,
	}
}

func (e *embedder) embed(ctx context.Context, texts []string) ([][]float32, error) {
	var err error
	for attempt := range embedAttempts {
		if err := e.waitForTurn(ctx); err != nil {
			return nil, err
		}
		var vectors [][]float32
		var retryAfter time.Duration
		vectors, retryAfter, err = e.request(ctx, texts)
		if err == nil || errors.Is(err, errRejected) || ctx.Err() != nil {
			return vectors, err
		}
		backoff := e.baseDelay << attempt
		e.pause(max(retryAfter, backoff/2+rand.N(backoff/2)))
	}
	return nil, fmt.Errorf("gave up after %d attempts: %w", embedAttempts, err)
}

func (e *embedder) request(ctx context.Context, texts []string) (_ [][]float32, retryAfter time.Duration, _ error) {
	body, err := json.Marshal(map[string]any{"input": texts, "model": "default"})
	if err != nil {
		return nil, 0, err
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, e.url, bytes.NewReader(body))
	if err != nil {
		return nil, 0, err
	}
	req.Header.Set("Content-Type", "application/json")
	resp, err := e.http.Do(req)
	if err != nil {
		return nil, 0, err
	}
	defer resp.Body.Close() //nolint:errcheck

	if resp.StatusCode != http.StatusOK {
		detail, _ := io.ReadAll(io.LimitReader(resp.Body, 300))
		err := fmt.Errorf("%s: %s", resp.Status, detail)
		if resp.StatusCode == http.StatusTooManyRequests || resp.StatusCode >= 500 {
			seconds, _ := strconv.Atoi(resp.Header.Get("Retry-After"))
			return nil, time.Duration(seconds) * time.Second, err
		}
		return nil, 0, fmt.Errorf("%w: %w", errRejected, err)
	}

	var answer struct {
		Data []struct {
			Index     int       `json:"index"`
			Embedding []float32 `json:"embedding"`
		} `json:"data"`
	}
	if err := json.NewDecoder(resp.Body).Decode(&answer); err != nil {
		return nil, 0, err
	}
	vectors := make([][]float32, len(texts))
	for _, d := range answer.Data {
		if d.Index >= 0 && d.Index < len(vectors) {
			vectors[d.Index] = d.Embedding
		}
	}
	for i, v := range vectors {
		if len(v) == 0 {
			return nil, 0, fmt.Errorf("no vector for text %d of %d", i+1, len(texts))
		}
	}
	return vectors, 0, nil
}

func (e *embedder) pause(d time.Duration) {
	e.mu.Lock()
	defer e.mu.Unlock()
	if until := time.Now().Add(d); until.After(e.resumeAt) {
		e.resumeAt = until
	}
}

func (e *embedder) waitForTurn(ctx context.Context) error {
	for {
		e.mu.Lock()
		wait := time.Until(e.resumeAt)
		e.mu.Unlock()
		if wait <= 0 {
			return ctx.Err()
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(wait):
		}
	}
}
