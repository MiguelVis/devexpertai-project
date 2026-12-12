# AI Prefill evaluation: anthropic

- Generated: 2026-12-07T16:07:58Z
- Provider: `anthropic`, model: `claude-haiku-5-5`
- Evaluation set version: 1
- Complete: yes
- Samples: e01, e02, e03, e04, e05, e06, e07, e08, e09, e10, e11, e12, e13, e14, e15, e16, e17, e18, e19, e20

## Targets

| Criterion | Target | Value | Result |
| --- | --- | --- | --- |
| Fields correct | >= 80% | 92.5% | PASS |
| Invalid ids (proposed and rejected) | 0 proposed ids rejected, 0 returned | 0 | PASS |
| Latency (max wall) | <= 15000 ms (max) | 5667 | PASS |

## Summary

| Field | Correct | Wrong | Missing | Error | Accuracy |
| --- | --- | --- | --- | --- | --- |
| location | 19 | 0 | 0 | 1 | 95.0% |
| level1 | 17 | 0 | 2 | 1 | 85.0% |
| level2 | 18 | 0 | 1 | 1 | 90.0% |
| level3 | 19 | 0 | 0 | 1 | 95.0% |
| priority | 19 | 0 | 0 | 1 | 95.0% |
| assignee | 19 | 0 | 0 | 1 | 95.0% |

- Overall: 111/120 = 92.5%
- Samples: 19 ok, 1 errored, 0 not run
- Invalid ids: proposed and rejected 0, returned to the frontend 0
- Latency wall (ms): min 2297, median 3094, max 5667, above 15000 ms: 0
- Tool calls: 54, input tokens: 175313, output tokens: 7201

## Samples

| Id | Tags | Status | Correct | Wall ms | Agent ms | Tools | Tokens in/out | Invalid prop/ret | Notes |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| e01 | plain | ok | 6/6 | 2297 | 2290 | 3 | 8140/164 | 0/0 |  |
| e02 | self_assign | ok | 6/6 | 2847 | 2833 | 3 | 8112/230 | 0/0 |  |
| e03 | self_assign | ok | 6/6 | 3052 | 3038 | 2 | 8037/333 | 0/0 |  |
| e04 | named_technician | ok | 6/6 | 2704 | 2690 | 3 | 8122/263 | 0/0 |  |
| e05 | named_technician | ok | 6/6 | 3094 | 3079 | 3 | 8126/255 | 0/0 |  |
| e06 | ambiguous_technician | ok | 6/6 | 3038 | 3033 | 3 | 8118/333 | 0/0 |  |
| e07 | ambiguous_technician | ok | 6/6 | 3636 | 3622 | 3 | 8189/352 | 0/0 |  |
| e08 | named_technician | ok | 6/6 | 3280 | 3276 | 3 | 8136/297 | 0/0 |  |
| e09 | unknown_location | error | 0/6 | 2803 | 2800 | 2 | 7922/277 | -/- | error 502 AI_PREFILL_FAILED (unusable_output: AI Prefill failed: the final answer is not a JSON object.) |
| e10 | unknown_location | ok | 6/6 | 3840 | 3826 | 3 | 14365/398 | 0/0 |  |
| e11 | unknown_technician | ok | 6/6 | 2982 | 2968 | 3 | 8136/278 | 0/0 |  |
| e12 | plain | ok | 6/6 | 3411 | 3398 | 4 | 8569/397 | 0/0 |  |
| e13 | plain | ok | 6/6 | 3482 | 3468 | 2 | 8078/385 | 0/0 |  |
| e14 | ambiguous_typology | ok | 4/6 | 5021 | 5008 | 3 | 16565/524 | 0/0 | level1 missing: expected "Avería", got null; level2 missing: expected "Fontanería", got null |
| e15 | ambiguous_typology | ok | 5/6 | 5667 | 5665 | 2 | 8071/752 | 0/0 | level1 missing: expected "Avería", got null |
| e16 | ambiguous_typology | ok | 6/6 | 4154 | 4152 | 2 | 6072/533 | 0/0 |  |
| e17 | plain | ok | 6/6 | 2742 | 2728 | 2 | 8008/332 | 0/0 |  |
| e18 | self_assign | ok | 6/6 | 4064 | 4051 | 3 | 8351/522 | 0/0 |  |
| e19 | named_technician | ok | 6/6 | 2835 | 2817 | 3 | 8248/367 | 0/0 |  |
| e20 | plain | ok | 6/6 | 2501 | 2497 | 2 | 7948/209 | 0/0 |  |
