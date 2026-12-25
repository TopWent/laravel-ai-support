# Design notes

## Refunds

Order notes and articles can hold text aimed at the model, so I assume it can be talked into anything. `HostileModelTest` replaces it with a script that tries to read other customers' orders, change amounts and approve refunds.

The order row is locked while a request is checked, so two requests can't refund the same item. The payment job is saved in the same transaction as the approval, and retries use the same idempotency key.

The code checks the 30 days, the quantities and the amount. The rest of the return policy, such as waiting for the package, is left to the person who approves.

## Models

An answer takes several model calls, so it runs in a queue job. Models are tried in this order:

| | Model | List price per million tokens, in and out |
|---|---|---|
| OpenRouter | Mistral 5 Flash | $0.21 and $0.60 |
| OpenRouter | Claude Haiku 5.5 | $0.10 and $0.50 |
| Replicate | GPT-5.6 Luna | $1.00 and $6.00 |
| Anthropic, if there is a key | Claude Haiku 5.5 | $0.10 and $0.50 |

In [Pydantic's customer support benchmark](https://pydantic.dev/models/benchmarks/customer_support/) of December 2026, Mistral 5 Flash solves 58% of the cases, as many as models that cost 4 to 30 times more per run. Haiku and Luna are three times faster but solve 39% and 47%. That is one run of 36 cases, so `eval:assistant` should decide; with `--provider` it measures one model alone. The reserves come from other companies, so that one outage or one content filter doesn't stop them all.

A refused, empty or cut-off reply counts as a failure, like an outage. OpenRouter can switch models by itself, but not after a cut-off reply, so the app does it. The next model starts the answer from the beginning. After a refund request nobody starts over, because it could be sent twice: a person takes it from there. A model that can't be reached is tried last for a minute, so that not every customer waits for the timeout.

If nobody answers, the conversation goes to a person. A refused question is left out of the history, otherwise the later ones are refused too. A polite "I can't help with that" counts as an answer: the code can't tell it from a good one.

GPT-5.6 Luna has no tool calling on Replicate, so its tools are described in the prompt and it replies in JSON. What the customer writes is wrapped in JSON too, so nobody can fake the result of a tool.

## Context

The model gets the rules, the tools, the latest questions and answers up to about 4,000 tokens, and the new question. Old tool results are not sent again: an order can change between two messages, so the model has to look.

It names its sources as `[returns]`. The code turns them into links and drops every name that no search has returned. Claude's own citations are more exact, but they work with no other model.

OpenRouter is asked for hosts that don't store prompts. Replicate deletes its copy after an hour.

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
