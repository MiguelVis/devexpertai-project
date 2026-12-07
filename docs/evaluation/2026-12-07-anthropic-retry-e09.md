# AI Prefill evaluation: anthropic

- Generated: 2026-12-07T16:08:02Z
- Provider: `anthropic`, model: `claude-haiku-5-5`
- Evaluation set version: 1
- Complete: no (targets not evaluated)
- Samples: e09

## Targets

| Criterion | Target | Value | Result |
| --- | --- | --- | --- |
| Fields correct | >= 80% | 83.3% | n/a |
| Invalid ids (proposed and rejected) | 0 proposed ids rejected, 0 returned | 0 | n/a |
| Latency (max wall) | <= 15000 ms (max) | 2190 | n/a |

## Summary

| Field | Correct | Wrong | Missing | Error | Accuracy |
| --- | --- | --- | --- | --- | --- |
| location | 0 | 1 | 0 | 0 | 0.0% |
| level1 | 1 | 0 | 0 | 0 | 100.0% |
| level2 | 1 | 0 | 0 | 0 | 100.0% |
| level3 | 1 | 0 | 0 | 0 | 100.0% |
| priority | 1 | 0 | 0 | 0 | 100.0% |
| assignee | 1 | 0 | 0 | 0 | 100.0% |

- Overall: 5/6 = 83.3%
- Samples: 1 ok, 0 errored, 0 not run
- Invalid ids: proposed and rejected 0, returned to the frontend 0
- Latency wall (ms): min 2190, median 2190, max 2190, above 15000 ms: 0
- Tool calls: 2, input tokens: 7922, output tokens: 137

## Samples

| Id | Tags | Status | Correct | Wall ms | Agent ms | Tools | Tokens in/out | Invalid prop/ret | Notes |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| e09 | unknown_location | ok | 5/6 | 2190 | 2173 | 2 | 7922/137 | 0/0 | location wrong: expected null, got "207" |
