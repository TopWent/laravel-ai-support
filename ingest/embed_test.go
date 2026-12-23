package main

import (
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"slices"
	"strings"
	"sync/atomic"
	"testing"
	"time"
)

func fakeModel(t *testing.T, hook func(w http.ResponseWriter, texts []string) (handled bool)) *embedder {
	t.Helper()
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		var body struct{ Input []string }
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
			t.Error(err)
		}
		if hook != nil && hook(w, body.Input) {
			return
		}
		data := make([]map[string]any, len(body.Input))
		for i, text := range body.Input {
			vector := make([]float32, 384)
			vector[0] = float32(len(text))
			data[i] = map[string]any{"index": i, "embedding": vector}
		}
		slices.Reverse(data)
		_ = json.NewEncoder(w).Encode(map[string]any{"data": data})
	}))
	t.Cleanup(server.Close)
	e := newEmbedder(server.URL)
	e.baseDelay = time.Millisecond
	return e
}

func TestEmbedKeepsOrder(t *testing.T) {
	vectors, err := fakeModel(t, nil).embed(t.Context(), []string{"a", "bb", "ccc"})
	if err != nil {
		t.Fatal(err)
	}
	for i, v := range vectors {
		if v[0] != float32(i+1) {
			t.Errorf("text %d got the vector of a text with length %v", i, v[0])
		}
	}
}

func TestOverloadPausesEveryCaller(t *testing.T) {
	var calls atomic.Int32
	e := fakeModel(t, func(w http.ResponseWriter, _ []string) bool {
		if calls.Add(1) > 1 {
			return false
		}
		w.Header().Set("Retry-After", "1")
		w.WriteHeader(http.StatusTooManyRequests)
		return true
	})
	start := time.Now()
	first := make(chan error, 1)
	go func() {
		_, err := e.embed(t.Context(), []string{"a"})
		first <- err
	}()
	time.Sleep(200 * time.Millisecond)
	if _, err := e.embed(t.Context(), []string{"b"}); err != nil {
		t.Fatal(err)
	}
	if waited := time.Since(start); waited < time.Second {
		t.Errorf("the second caller went ahead after %v", waited)
	}
	if err := <-first; err != nil {
		t.Error(err)
	}
}

func TestEmbedErrors(t *testing.T) {
	for _, tc := range []struct {
		name     string
		status   int
		rejected bool
		calls    int32
	}{
		{"server error is retried", 503, false, embedAttempts},
		{"bad input is not", 422, true, 1},
	} {
		t.Run(tc.name, func(t *testing.T) {
			var calls atomic.Int32
			e := fakeModel(t, func(w http.ResponseWriter, _ []string) bool {
				calls.Add(1)
				http.Error(w, "details", tc.status)
				return true
			})
			_, err := e.embed(t.Context(), []string{"a"})
			if err == nil || errors.Is(err, errRejected) != tc.rejected || !strings.Contains(err.Error(), "details") {
				t.Errorf("unexpected error: %v", err)
			}
			if calls.Load() != tc.calls {
				t.Errorf("%d calls, want %d", calls.Load(), tc.calls)
			}
		})
	}
}
