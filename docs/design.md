# Design notes

## Refunds

Order notes and articles can hold text aimed at the model, so I assume it can be talked into anything. `HostileModelTest` replaces it with a script that tries to read other customers' orders, change amounts and approve refunds.

The order row is locked while a request is checked, so two requests can't refund the same item. The payment job is saved in the same transaction as the approval, and retries use the same idempotency key.

The code checks the 30 days, the quantities and the amount. The rest of the return policy, such as waiting for the package, is left to the person who approves.

## Conversations

An answer takes several model calls, so it runs in a queue job.

Claude rejects old thinking blocks if the prompt or the tools have changed since, so each conversation keeps the ones it started with. A question the model refused is removed from the history, otherwise it refuses the later ones too.

I use Anthropic's PHP SDK and not Laravel's AI SDK: in version 1.7 tools can only return text, so the answers would lose their sources.

## Search

Articles are split by heading. A question gets the four closest chunks.

| | Right article first | In the top 4 |
|---|---|---|
| Vectors | 81% | 95% |
| Full-text search | 48% | 67% |
| Both, rank fusion | 66% | 95% |

Hybrid search puts the right article first less often: customers rarely use the words from the articles. Two MiniLM rerankers were within noise on 58 questions, so I left them out. I compared all of these in a throwaway script; `eval:retrieval` measures only what the shop uses.

A similarity cutoff doesn't separate questions that have no answer: at 0.5 it stops 3 of 20, the rest is up to the model.

There is no vector index. A full scan of 50,000 chunks takes 40 to 125 ms on my desktop, depending on their length.

## Why Go

For 18 articles a queued job would be enough. The indexer is meant for large imports, where chunks from many articles go to the model in one batch. Short chunks run at about 100 per second that way, against 35 to 60 one by one. Chunks at the 900-byte limit gain nothing. Laravel's queue runs one job per process, so either way this needed its own loop, and concurrent requests are simpler in Go.

A trigger marks changed articles, and the indexer picks them up with `FOR UPDATE SKIP LOCKED`. If an article is edited while it is being indexed, the old result is thrown away.
