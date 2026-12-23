package main

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"time"

	"github.com/jackc/pgx/v5"
	"github.com/jackc/pgx/v5/pgxpool"
)

const (
	lease  = 2 * time.Minute
	unlock = `UPDATE article_ingestions SET locked_until = NULL WHERE article_id = $1`
)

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

type store struct{ pool *pgxpool.Pool }

func (s *store) claim(ctx context.Context, limit int) ([]article, error) {
	rows, _ := s.pool.Query(ctx, `
		UPDATE article_ingestions SET locked_until = now() + $2
		WHERE article_id IN (
			SELECT article_id FROM article_ingestions
			WHERE indexed_version < version
			  AND available_at <= now()
			  AND (locked_until IS NULL OR locked_until < now())
			ORDER BY available_at
			LIMIT $1
			FOR UPDATE SKIP LOCKED
		)
		RETURNING article_id`, limit, lease)
	ids, err := pgx.CollectRows(rows, pgx.RowTo[int64])
	if err != nil || len(ids) == 0 {
		return nil, err
	}

	// Not joined into the UPDATE: it could return the new version with the old text
	// when an edit commits while the UPDATE waits for the row.
	rows, _ = s.pool.Query(ctx, `
		SELECT a.id, i.version, a.title, a.body
		FROM article_ingestions i JOIN articles a ON a.id = i.article_id
		WHERE a.id = ANY($1)`, ids)
	return pgx.CollectRows(rows, pgx.RowToStructByPos[article])
}

func (s *store) save(ctx context.Context, a article, chunks []embeddedChunk) (saved bool, err error) {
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
			WHERE article_id = $1 AND version = $2`, a.ID, a.Version)
		if err != nil {
			return err
		}
		if tag.RowsAffected() == 0 {
			_, err := tx.Exec(ctx, unlock, a.ID)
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
	tag, err := s.pool.Exec(ctx, `
		UPDATE article_ingestions
		SET locked_until = NULL, last_error = $3,
		    available_at = CASE WHEN $4 THEN 'infinity' ELSE now() + $5 END
		WHERE article_id = $1 AND version = $2`,
		a.ID, a.Version, cause.Error(), errors.Is(cause, errRejected), delay)
	if err == nil && tag.RowsAffected() == 0 {
		_, err = s.pool.Exec(ctx, unlock, a.ID)
	}
	return err
}
