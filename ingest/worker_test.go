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
	return &store{pool: pool, timeout: 10 * time.Second}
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
	if n := count(t, s, `SELECT count(*) FROM article_chunks WHERE (embedding::real[])[1] = length(heading || E'\n' || content)`); n != 3 {
		t.Errorf("%d of 3 chunks have their own vector", n)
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
			http.Error(rw, "x"+strings.Repeat("é", 200), http.StatusUnprocessableEntity)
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
	if n := count(t, s, `SELECT count(*) FROM article_ingestions WHERE available_at BETWEEN now() + interval '50 min' AND now() + interval '1 hour'`); n != 1 {
		t.Error("the rejected article is not tried again in an hour")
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

func TestPostponedArticleIsPickedUpLater(t *testing.T) {
	s := testStore(t)
	w := newWorker(s, fakeModel(t, nil))
	w.pollEvery = 50 * time.Millisecond
	addArticle(t, s, "a", "text")
	exec(t, s.pool, `UPDATE article_ingestions SET available_at = now() + interval '300 ms'`)
	ctx, cancel := context.WithCancel(t.Context())
	done := make(chan error, 1)
	go func() { done <- w.run(ctx) }()

	deadline := time.Now().Add(5 * time.Second)
	for count(t, s, `SELECT count(*) FROM article_chunks`) != 1 {
		if time.Now().After(deadline) {
			t.Fatal("the article was not picked up")
		}
		time.Sleep(20 * time.Millisecond)
	}
	cancel()
	<-done
}

func TestShutdownGivesArticlesBack(t *testing.T) {
	s := testStore(t)
	ctx, cancel := context.WithCancel(t.Context())
	w := newWorker(s, fakeModel(t, func(http.ResponseWriter, []string) bool {
		cancel()
		time.Sleep(50 * time.Millisecond)
		return false
	}))
	addArticle(t, s, "a", "text")
	if _, err := w.round(ctx); err != nil {
		t.Fatal(err)
	}
	articles, err := s.claim(t.Context(), 10)
	if err != nil {
		t.Fatal(err)
	}
	if len(articles) != 1 {
		t.Error("the next worker cannot take the article at once")
	}
	if n := count(t, s, `SELECT count(*) FROM article_ingestions WHERE last_error IS NOT NULL`); n != 0 {
		t.Error("a normal shutdown was recorded as a failure")
	}
}

func TestLeaseOfACrashedWorkerRunsOut(t *testing.T) {
	s := testStore(t)
	addArticle(t, s, "a", "text")
	for _, want := range []int{1, 0} {
		if articles, err := s.claim(t.Context(), 10); err != nil || len(articles) != want {
			t.Fatalf("claimed %d articles, want %d (%v)", len(articles), want, err)
		}
	}
	exec(t, s.pool, `UPDATE article_ingestions SET locked_until = locked_until - $1::interval`, lease)
	drain(t, newWorker(s, fakeModel(t, nil)))
	if n := count(t, s, `SELECT count(*) FROM article_chunks`); n != 1 {
		t.Error("nobody took the article over")
	}
}

func TestSilentModelDoesNotOutliveTheLease(t *testing.T) {
	s := testStore(t)
	w := newWorker(s, fakeModel(t, func(http.ResponseWriter, []string) bool {
		time.Sleep(500 * time.Millisecond)
		return false
	}))
	if w.embedFor >= lease {
		t.Errorf("embedding may take %v, the lease is %v", w.embedFor, lease)
	}
	w.embedFor = 50 * time.Millisecond
	addArticle(t, s, "a", "text")
	start := time.Now()
	if _, err := w.round(t.Context()); err != nil {
		t.Fatal(err)
	}
	if took := time.Since(start); took > 400*time.Millisecond {
		t.Errorf("the round took %v", took)
	}
	if n := count(t, s, `SELECT count(*) FROM article_ingestions WHERE locked_until IS NULL AND last_error LIKE '%deadline%'`); n != 1 {
		t.Error("the article was not given back with a reason")
	}
}

func TestLongImportDoesNotHoldUpOtherArticles(t *testing.T) {
	s := testStore(t)
	addArticle(t, s, "a", "old")
	addArticle(t, s, "b", "text")
	tx, err := s.pool.Begin(t.Context())
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = tx.Rollback(context.Background()) }()
	var once sync.Once
	w := newWorker(s, fakeModel(t, func(http.ResponseWriter, []string) bool {
		once.Do(func() {
			if _, err := tx.Exec(context.Background(), `UPDATE articles SET body = 'new' WHERE slug = 'a'`); err != nil {
				t.Error(err)
			}
		})
		return false
	}))
	start := time.Now()
	drain(t, w)
	if took := time.Since(start); took > 5*time.Second {
		t.Errorf("waited %v for the import", took)
	}
	if n := count(t, s, `SELECT count(*) FROM article_chunks WHERE content = 'text'`); n != 1 {
		t.Error("the other article was not indexed")
	}
	if err := tx.Commit(t.Context()); err != nil {
		t.Fatal(err)
	}
	drain(t, w)
	if n := count(t, s, `SELECT count(*) FROM article_chunks WHERE content = 'new'`); n != 1 {
		t.Error("the imported text was not indexed")
	}
}

func TestLockedArticleDoesNotHoldUpTheOthers(t *testing.T) {
	s := testStore(t)
	addArticle(t, s, "a", "text")
	addArticle(t, s, "b", "text")
	tx, err := s.pool.Begin(t.Context())
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = tx.Rollback(context.Background()) }()
	if _, err := tx.Exec(t.Context(), `SELECT 1 FROM articles WHERE slug = 'a' FOR UPDATE`); err != nil {
		t.Fatal(err)
	}
	start := time.Now()
	drain(t, newWorker(s, fakeModel(t, nil)))
	if took := time.Since(start); took > 5*time.Second {
		t.Errorf("waited %v for the lock", took)
	}
	if n := count(t, s, `SELECT count(*) FROM article_chunks`); n != 1 {
		t.Errorf("%d articles indexed, want 1", n)
	}
}

func TestHugeArticleDoesNotStarveTheOthers(t *testing.T) {
	s := testStore(t)
	addArticle(t, s, "huge", strings.Repeat("## Section\ntext\n", 200))
	addArticle(t, s, "small", "text")
	w := newWorker(s, fakeModel(t, func(http.ResponseWriter, []string) bool {
		time.Sleep(50 * time.Millisecond)
		return false
	}))
	w.textsPerBatch, w.batchesInFlight, w.embedFor = 1, 1, 500*time.Millisecond
	if _, err := w.round(t.Context()); err != nil {
		t.Fatal(err)
	}
	if n := count(t, s, `SELECT count(*) FROM article_chunks`); n != 1 {
		t.Error("the small article was not indexed")
	}
	const failing = `SELECT count(*) FROM article_ingestions WHERE last_error LIKE '%deadline%'`
	if n := count(t, s, failing); n != 0 {
		t.Error("an article that did not fit into the round is shown as failing")
	}
	if _, err := w.round(t.Context()); err != nil {
		t.Fatal(err)
	}
	if n := count(t, s, failing); n != 1 {
		t.Error("an article that is too long for a whole round is not reported")
	}
}

func TestBlockedSaveDoesNotStopTheWorker(t *testing.T) {
	s := testStore(t)
	w := newWorker(s, fakeModel(t, nil))
	addArticle(t, s, "a", "old")
	drain(t, w)
	tx, err := s.pool.Begin(t.Context())
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = tx.Rollback(context.Background()) }()
	if _, err := tx.Exec(t.Context(), `UPDATE article_chunks SET content = 'x'`); err != nil {
		t.Fatal(err)
	}
	exec(t, s.pool, `UPDATE articles SET body = 'new'`)
	addArticle(t, s, "b", "a longer text")

	s.timeout = 200 * time.Millisecond
	if _, err := w.round(t.Context()); err != nil {
		t.Fatal(err)
	}
	if n := count(t, s, `SELECT count(*) FROM article_chunks WHERE content = 'a longer text'`); n != 1 {
		t.Error("the other article was not indexed")
	}
	if n := count(t, s, `SELECT count(*) FROM article_ingestions WHERE locked_until IS NULL AND last_error LIKE '%save article%'`); n != 1 {
		t.Error("the blocked article was not given back with a reason")
	}
}

func TestBrokenResultIsReported(t *testing.T) {
	s := testStore(t)
	w := newWorker(s, fakeModel(t, func(rw http.ResponseWriter, _ []string) bool {
		_, _ = rw.Write([]byte(`{"data": [{"index": 0, "embedding": [1, 2]}]}`))
		return true
	}))
	addArticle(t, s, "a", "text")
	if _, err := w.round(t.Context()); err != nil {
		t.Fatal(err)
	}
	if n := count(t, s, `SELECT count(*) FROM article_ingestions WHERE last_error LIKE '%dimensions%'`); n != 1 {
		t.Error("the reason was not recorded")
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
