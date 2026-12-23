# Laravel AI support

Support chat for a small coffee shop. The assistant answers from the help articles, looks up the customer's orders and sends refund requests. Staff approve the refunds.

![Chat, refund request and approval](docs/demo.gif)

Recorded without an API key, so the answers come from a few fixed rules and not from Claude.

## Run

```sh
docker compose up --build --wait
```

Open http://localhost:8000, demo accounts are on the login page. The first start downloads a 130 MB embedding model.

To talk to Claude, copy `.env.example` to `.env` and add your `ANTHROPIC_API_KEY`. The default model, Claude Opus 5.6, requires 30-day data retention.

## How it works

```mermaid
flowchart LR
    U[Customer, staff] --> W[Laravel]
    W -- job --> Q[Queue worker]
    Q <--> M[Claude]
    Q --> P[Payment provider]
    W --> DB[(PostgreSQL, pgvector)]
    Q --> DB
    DB -- changed articles --> G[Go indexer]
    G --> E[Embedding model]
    G --> DB
    Q --> E
```

- Tools only see the orders of the logged-in customer.
- The model can request a refund. PHP calculates the amount and a person approves it.
- A retried payment uses the same idempotency key.
- When the model fails or the daily budget is spent, the conversation goes to a person.
- Staff see every tool call and the cost of each conversation.

Design notes are in [docs/design.md](docs/design.md).

## Tests

```sh
docker compose -f compose.test.yaml run --build --rm php
docker compose -f compose.test.yaml run --build --rm go
```

Search quality, 58 questions: the right article comes first in 45 and is in the top five in 54.

```sh
docker compose exec worker php artisan eval:retrieval
```

There are also 25 test conversations for the real model, including prompt injections. They need an API key and haven't been run yet.

```sh
docker compose exec worker php artisan eval:assistant
```

## Not done

- Payments are a stub.
- Handing over to a person only marks the conversation, no email is sent.
- No streaming, the page polls.
- A refund that fails eight times ends up in `failed_jobs` and nobody is notified.
- Search works in English only.

MIT
