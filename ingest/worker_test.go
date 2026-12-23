package main

import (
	"context"
	"errors"
	"fmt"
	"net/http"
	"os"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/jackc/pgx/v5/pgxpool"
)

func testStore(t *testing.T) *store {
	t.Helper()
	url := os.Getenv("TEST_DATABASE_URL")
	if url == "" {
		t.Skip("TEST_DATABASE_URL is not set")
	}
	pool, err := pgxpool.New(t.Context(), url)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(pool.Close)
	exec(t, pool, `TRUNCATE articles CASCADE`)
	return &store{pool}
}

func exec(t *testing.T, pool *pgxpool.Pool, sql string, args ...any) {
	t.Helper()
	if _, err := pool.Exec(context.WithoutCancel(t.Context()), sql, args...); err != nil {
		t.Fatal(err)
	}
}

func count(t *testing.T, s *store, sql string) (n int) {
	t.Helper()
	if err := s.pool.QueryRow(t.Context(), sql).Scan(&n); err != nil {
		t.Fatal(err)
	}
	return n
}

func addArticle(t *testing.T, s *store, slug, body string) {
	t.Helper()
	exec(t, s.pool, `INSERT INTO articles (slug, title, body) VALUES ($1, $1, $2)`, slug, body)
}

func drain(t *testing.T, w *worker) {
	t.Helper()
	for {
		n, err := w.round(t.Context())
		if err != nil {
			t.Fatal(err)
		}
		if n == 0 {
			return
		}
	}
}

func TestReindexReplacesChunks(t *testing.T) {
	s := testStore(t)
	w := newWorker(s, fakeModel(t, nil))
	addArticle(t, s, "a", "## One\n1\n## Two\n2\n## Three\n3")
	drain(t, w)
	if n := count(t, s, `SELECT count(*) FROM article_chunks`); n != 3 {
		t.Fatalf("%d chunks, want 3", n)
	}
	exec(t, s.pool, `UPDATE articles SET body = 'short'`)
	drain(t, w)
	if n := count(t, s, `SELECT count(*) FROM article_chunks WHERE content = 'short'`); n != 1 {
		t.Error("the new text is missing")
	}
	if n := count(t, s, `SELECT count(*) FROM article_chunks`); n != 1 {
		t.Errorf("%d chunks, want 1: old chunks were left behind", n)
	}
}

func TestBatchMixesArticles(t *testing.T) {
	s := testStore(t)
	var mu sync.Mutex
	var sizes []int
	w := newWorker(s, fakeModel(t, func(_ http.ResponseWriter, texts []string) bool {
		mu.Lock()
		defer mu.Unlock()
		sizes = append(sizes, len(texts))
		return false
	}))
	for i := range 40 {
		addArticle(t, s, fmt.Sprint("a", i), "text")
	}
	drain(t, w)
	slices.Sort(sizes)
	if !slices.Equal(sizes, []int{8, 32}) {
		t.Errorf("40 one-chunk articles were sent in batches of %v", sizes)
	}
}

func TestEditDuringEmbeddingWins(t *testing.T) {
	s := testStore(t)
	edited := false
	w := newWorker(s, fakeModel(t, func(_ http.ResponseWriter, _ []string) bool {
		if !edited {
			edited = true
			exec(t, s.pool, `UPDATE articles SET body = 'new'`)
		}
		return false
	}))
	addArticle(t, s, "a", "old")
	if _, err := w.round(t.Context()); err != nil {
		t.Fatal(err)
	}
	if n := count(t, s, `SELECT count(*) FROM article_chunks`); n != 0 {
		t.Fatal("the outdated text was saved")
	}
	drain(t, w)
	if n := count(t, s, `SELECT count(*) FROM article_chunks WHERE content = 'new'`); n != 1 {
		t.Error("the new text was not indexed")
	}
}

func TestRejectedArticleDoesNotBlockItsBatch(t *testing.T) {
	s := testStore(t)
	w := newWorker(s, fakeModel(t, func(rw http.ResponseWriter, texts []string) bool {
		if slices.ContainsFunc(texts, func(s string) bool { return strings.Contains(s, "poison") }) {
			http.Error(rw, "cannot tokenize", http.StatusUnprocessableEntity)
			return true
		}
		return false
	}))
	for i := range 10 {
		addArticle(t, s, fmt.Sprint("a", i), "fine")
	}
	addArticle(t, s, "bad", "poison")
	drain(t, w)
	if n := count(t, s, `SELECT count(*) FROM article_chunks`); n != 10 {
		t.Errorf("%d articles indexed, want 10", n)
	}
	exec(t, s.pool, `UPDATE articles SET body = 'cured' WHERE slug = 'bad'`)
	drain(t, w)
	if n := count(t, s, `SELECT count(*) FROM article_ingestions WHERE indexed_version = version AND last_error IS NULL`); n != 11 {
		t.Errorf("%d articles up to date after the fix, want 11", n)
	}
}

func TestOutageIsRetried(t *testing.T) {
	s := testStore(t)
	down := true
	w := newWorker(s, fakeModel(t, func(rw http.ResponseWriter, _ []string) bool {
		if down {
			rw.WriteHeader(http.StatusServiceUnavailable)
		}
		return down
	}))
	w.retryAfter = 0
	addArticle(t, s, "a", "text")
	if _, err := w.round(t.Context()); err != nil {
		t.Fatal(err)
	}
	if n := count(t, s, `SELECT count(*) FROM article_ingestions WHERE last_error LIKE '%503%'`); n != 1 {
		t.Error("the reason was not recorded")
	}
	down = false
	drain(t, w)
	if n := count(t, s, `SELECT count(*) FROM article_chunks`); n != 1 {
		t.Error("not indexed after the model came back")
	}
}

func TestWorkersShareTheQueue(t *testing.T) {
	s := testStore(t)
	var mu sync.Mutex
	seen := map[string]int{}
	model := fakeModel(t, func(_ http.ResponseWriter, texts []string) bool {
		mu.Lock()
		defer mu.Unlock()
		for _, text := range texts {
			seen[text]++
		}
		return false
	})
	exec(t, s.pool, `INSERT INTO articles (slug, title, body) SELECT 'a' || n, 'a' || n, 'text' FROM generate_series(1, 300) n`)
	var wg sync.WaitGroup
	for range 4 {
		wg.Go(func() { drain(t, newWorker(s, model)) })
	}
	wg.Wait()
	if n := count(t, s, `SELECT count(*) FROM article_chunks`); n != 300 {
		t.Errorf("%d articles indexed, want 300", n)
	}
	for text, times := range seen {
		if times > 1 {
			t.Errorf("%q was embedded %d times", text, times)
		}
	}
}

func TestNotificationWakesTheWorker(t *testing.T) {
	s := testStore(t)
	w := newWorker(s, fakeModel(t, nil))
	w.pollEvery = time.Hour
	ctx, cancel := context.WithCancel(t.Context())
	done := make(chan error, 1)
	go func() { done <- w.run(ctx) }()

	for i, slug := range []string{"first", "second"} {
		addArticle(t, s, slug, "text")
		deadline := time.Now().Add(5 * time.Second)
		for count(t, s, `SELECT count(*) FROM article_chunks`) != i+1 {
			if time.Now().After(deadline) {
				t.Fatalf("the %s article was not picked up", slug)
			}
			time.Sleep(20 * time.Millisecond)
		}
	}
	cancel()
	if err := <-done; !errors.Is(err, context.Canceled) {
		t.Errorf("run returned %v", err)
	}
}

func TestShutdownGivesArticlesBack(t *testing.T) {
	s := testStore(t)
	ctx, cancel := context.WithCancel(t.Context())
	w := newWorker(s, fakeModel(t, func(http.ResponseWriter, []string) bool {
		cancel()
		time.Sleep(50 * time.Millisecond)
		return false
	}))
	w.retryAfter = 0
	addArticle(t, s, "a", "text")
	if _, err := w.round(ctx); err != nil {
		t.Fatal(err)
	}
	articles, err := s.claim(t.Context(), 10)
	if err != nil {
		t.Fatal(err)
	}
	if len(articles) != 1 {
		t.Error("the article stays locked until the lease runs out")
	}
}

func TestEditDuringFailureIsNotHeldBack(t *testing.T) {
	s := testStore(t)
	edited := false
	w := newWorker(s, fakeModel(t, func(rw http.ResponseWriter, _ []string) bool {
		if edited {
			return false
		}
		edited = true
		exec(t, s.pool, `UPDATE articles SET body = 'new'`)
		http.Error(rw, "cannot tokenize", http.StatusUnprocessableEntity)
		return true
	}))
	addArticle(t, s, "a", "old")
	drain(t, w)
	if n := count(t, s, `SELECT count(*) FROM article_chunks WHERE content = 'new'`); n != 1 {
		t.Error("the new text waits for the lease of the old one")
	}
}
