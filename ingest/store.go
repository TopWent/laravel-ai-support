package main

import (
	"context"
	"encoding/json"
	"fmt"
	"time"

	"github.com/jackc/pgx/v5"
	"github.com/jackc/pgx/v5/pgxpool"
)

const lease = 2 * time.Minute

const unchanged = `(
	SELECT i.article_id FROM article_ingestions i JOIN articles a ON a.id = i.article_id
	WHERE i.article_id = $1 AND i.version = $2
	FOR UPDATE OF i SKIP LOCKED
	FOR KEY SHARE OF a SKIP LOCKED
)`

type article struct {
	ID      int64
	Version int
	Title   string
	Body    string
}

type embeddedChunk struct {
	chunk
	vector []float32
}

type store struct {
	pool    *pgxpool.Pool
	timeout time.Duration
}

func (s *store) claim(ctx context.Context, limit int) ([]article, error) {
	rows, _ := s.pool.Query(ctx, `
		WITH due AS MATERIALIZED (
			SELECT article_id FROM article_ingestions
			WHERE indexed_version < version
				AND available_at <= now()
				AND (locked_until IS NULL OR locked_until < now())
			ORDER BY available_at
			LIMIT $1
			FOR UPDATE SKIP LOCKED
		)
		UPDATE article_ingestions i SET locked_until = now() + $2
		FROM due WHERE i.article_id = due.article_id
		RETURNING i.article_id`, limit, lease)
	ids, err := pgx.CollectRows(rows, pgx.RowTo[int64])
	if err != nil || len(ids) == 0 {
		return nil, err
	}

	// A join in the UPDATE could return the new version with the old text.
	rows, _ = s.pool.Query(ctx, `
		SELECT a.id, i.version, a.title, a.body
		FROM article_ingestions i JOIN articles a ON a.id = i.article_id
		WHERE a.id = ANY($1)
		ORDER BY length(a.body)`, ids)
	return pgx.CollectRows(rows, pgx.RowToStructByPos[article])
}

func (s *store) save(ctx context.Context, a article, chunks []embeddedChunk) (saved bool, err error) {
	ctx, cancel := context.WithTimeout(ctx, s.timeout)
	defer cancel()
	positions := make([]int, len(chunks))
	headings := make([]string, len(chunks))
	contents := make([]string, len(chunks))
	vectors := make([]string, len(chunks))
	for i, c := range chunks {
		vector, err := json.Marshal(c.vector)
		if err != nil {
			return false, err
		}
		positions[i], headings[i], contents[i], vectors[i] = i, c.heading, c.content, string(vector)
	}

	err = pgx.BeginFunc(ctx, s.pool, func(tx pgx.Tx) error {
		tag, err := tx.Exec(ctx, `
			UPDATE article_ingestions
			SET indexed_version = version, locked_until = NULL, last_error = NULL
			WHERE article_id = `+unchanged, a.ID, a.Version)
		if err != nil || tag.RowsAffected() == 0 {
			return err
		}
		saved = true
		if _, err := tx.Exec(ctx, `DELETE FROM article_chunks WHERE article_id = $1`, a.ID); err != nil {
			return err
		}
		_, err = tx.Exec(ctx, `
			INSERT INTO article_chunks (article_id, position, heading, content, embedding)
			SELECT $1, position, heading, content, embedding::vector
			FROM unnest($2::int[], $3::text[], $4::text[], $5::text[]) AS c (position, heading, content, embedding)`,
			a.ID, positions, headings, contents, vectors)
		return err
	})
	if err != nil {
		return false, fmt.Errorf("save article %d: %w", a.ID, err)
	}
	return saved, nil
}

func (s *store) postpone(ctx context.Context, a article, delay time.Duration, cause error) error {
	ctx, cancel := context.WithTimeout(ctx, s.timeout)
	defer cancel()
	_, err := s.pool.Exec(ctx, `
		UPDATE article_ingestions
		SET locked_until = NULL, last_error = $3, available_at = now() + $4
		WHERE article_id = `+unchanged, a.ID, a.Version, cause.Error(), delay)
	return err
}

func (s *store) release(ctx context.Context, a article) error {
	ctx, cancel := context.WithTimeout(ctx, s.timeout)
	defer cancel()
	_, err := s.pool.Exec(ctx, `
		UPDATE article_ingestions
		SET locked_until = NULL
		WHERE article_id = `+unchanged, a.ID, a.Version)
	return err
}
