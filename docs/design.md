# Design notes

## Refunds

The assistant reads order notes and articles written by other people, so I assume the model can be talked into anything. `HostileModelTest` replaces it with a script that tries to read other customers' orders, change amounts and approve refunds.

The order row is locked while a request is checked, so two requests can't refund the same item. The payment job is saved in the same transaction as the approval.

## Conversations

An answer takes several model calls, so it runs in a queue job.

Claude rejects old thinking blocks if the prompt or the tools have changed since. Each conversation therefore stores the prompt and tools it started with, and a new release only affects new conversations.

## Search

Articles are split by heading. A question gets the five closest chunks.

| | Right article first | In the top 4 |
|---|---|---|
| Vectors | 78% | 93% |
| Full-text search | 43% | 64% |
| Both, rank fusion | 60% | 90% |
| Vectors + MiniLM-L6 reranker | 83% | 90% |
| Vectors + MiniLM-L12 reranker | 76% | 88% |

Hybrid search made it worse: customers rarely use the words from the articles. With 58 questions the rerankers are within noise, so I left them out.

A similarity cut-off doesn't separate questions that have no answer. At 0.5 it stops 3 of 20, the rest is up to the model.

There is no vector index. A full scan of 50,000 chunks takes 34 ms on my desktop.

## Why Go

For 18 articles a queued job would be enough. The indexer is meant for large imports, where chunks from many articles go to the model in one batch. Batches of 32 gave 77 chunks per second against 40 one by one. Laravel's queue runs one job per process, so batching across articles there means writing a second queue.

A trigger marks changed articles, and the indexer picks them up with `FOR UPDATE SKIP LOCKED`. If an article is edited while it is being indexed, the old result is thrown away.
