# Laravel AI support

Support chat for an online coffee equipment shop. The assistant answers from the help articles, looks up orders and sends refund requests for staff to approve.

PHP 8.4, Laravel 13, Livewire 4, Go 1.27, PostgreSQL 18 with pgvector, Claude Opus 5.6.

![Chat, refund request and approval](docs/demo.gif)

Recorded without an API key: the answers come from a few fixed rules, not from Claude.

## Run

```sh
docker compose up --build --wait
```

Open http://localhost:8000. Demo accounts are on the login page.

To talk to Claude, copy `.env.example` to `.env`, add your `ANTHROPIC_API_KEY` and run the command again. On ARM, set `EMBEDDINGS_TAG` there before the first start.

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
- The model can only request a refund. PHP calculates the amount and a person approves it.
- When the model fails or a daily budget is spent (per shop and per customer), the conversation goes to a person.
- Staff see every tool call and the cost of each conversation.

More in [docs/design.md](docs/design.md).

## Tests

```sh
docker compose -f compose.test.yaml run --build --rm php
docker compose -f compose.test.yaml run --build --rm go
```

Search is measured on 58 questions: the right article comes first in 47 and is in the top four in 55. The 25 test conversations with Claude need an API key and haven't been run yet.

```sh
docker compose exec worker php artisan eval:retrieval
docker compose exec worker php artisan eval:assistant
```

## Not done

- Payments are a stub and no emails are sent.
- No streaming; the page polls.
- Nobody is notified when a payment fails; the refund goes back to the staff list.
- Search works in English only.
- The Docker setup is a local demo: known passwords, no sign-up, no HTTPS.

MIT
