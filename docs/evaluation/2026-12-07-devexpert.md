# AI Prefill evaluation: devexpert

- Generated: 2026-12-07T16:09:30Z
- Provider: `devexpert`, model: `chat`
- Evaluation set version: 1
- Complete: yes
- Samples: e01, e02, e03, e04, e05, e06, e07, e08, e09, e10, e11, e12, e13, e14, e15, e16, e17, e18, e19, e20

## Targets

| Criterion | Target | Value | Result |
| --- | --- | --- | --- |
| Fields correct | >= 80% | 97.5% | PASS |
| Invalid ids (proposed and rejected) | 0 proposed ids rejected, 0 returned | 0 | PASS |
| Latency (max wall) | <= 15000 ms (max) | 8143 | PASS |

## Summary

| Field | Correct | Wrong | Missing | Error | Accuracy |
| --- | --- | --- | --- | --- | --- |
| location | 20 | 0 | 0 | 0 | 100.0% |
| level1 | 19 | 0 | 1 | 0 | 95.0% |
| level2 | 20 | 0 | 0 | 0 | 100.0% |
| level3 | 19 | 1 | 0 | 0 | 95.0% |
| priority | 19 | 1 | 0 | 0 | 95.0% |
| assignee | 20 | 0 | 0 | 0 | 100.0% |

- Overall: 117/120 = 97.5%
- Samples: 20 ok, 0 errored, 0 not run
- Invalid ids: proposed and rejected 0, returned to the frontend 0
- Latency wall (ms): min 2563, median 3897, max 8143, above 15000 ms: 0
- Tool calls: 70, input tokens: 70348, output tokens: 8026

## Samples

| Id | Tags | Status | Correct | Wall ms | Agent ms | Tools | Tokens in/out | Invalid prop/ret | Notes |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| e01 | plain | ok | 6/6 | 2995 | 2976 | 2 | 4438/188 | 0/0 |  |
| e02 | self_assign | ok | 6/6 | 2846 | 2829 | 3 | 3530/190 | 0/0 |  |
| e03 | self_assign | ok | 6/6 | 6148 | 6140 | 5 | 2688/310 | 0/0 |  |
| e04 | named_technician | ok | 6/6 | 2563 | 2549 | 3 | 3508/201 | 0/0 |  |
| e05 | named_technician | ok | 6/6 | 4232 | 4227 | 4 | 4658/259 | 0/0 |  |
| e06 | ambiguous_technician | ok | 6/6 | 3195 | 3181 | 3 | 3502/246 | 0/0 |  |
| e07 | ambiguous_technician | ok | 6/6 | 5204 | 5200 | 3 | 3884/459 | 0/0 |  |
| e08 | named_technician | ok | 6/6 | 3692 | 3678 | 3 | 3519/443 | 0/0 |  |
| e09 | unknown_location | ok | 6/6 | 7364 | 7349 | 5 | 2728/466 | 0/0 |  |
| e10 | unknown_location | ok | 6/6 | 3051 | 3035 | 3 | 3493/291 | 0/0 |  |
| e11 | unknown_technician | ok | 6/6 | 4473 | 4457 | 5 | 4042/380 | 0/0 |  |
| e12 | plain | ok | 6/6 | 3278 | 3272 | 4 | 3841/360 | 0/0 |  |
| e13 | plain | ok | 6/6 | 3913 | 3899 | 3 | 3514/366 | 0/0 |  |
| e14 | ambiguous_typology | ok | 4/6 | 5461 | 5449 | 2 | 3148/936 | 0/0 | level3 wrong: expected null, got "Grifo gotea"; priority wrong: expected null, got "LOW" |
| e15 | ambiguous_typology | ok | 5/6 | 8143 | 8129 | 6 | 2970/1088 | 0/0 | level1 missing: expected "Avería", got null |
| e16 | ambiguous_typology | ok | 6/6 | 3880 | 3865 | 2 | 3446/338 | 0/0 |  |
| e17 | plain | ok | 6/6 | 3132 | 3127 | 3 | 3558/321 | 0/0 |  |
| e18 | self_assign | ok | 6/6 | 4400 | 4383 | 3 | 3786/626 | 0/0 |  |
| e19 | named_technician | ok | 6/6 | 5281 | 5265 | 5 | 2559/312 | 0/0 |  |
| e20 | plain | ok | 6/6 | 3557 | 3543 | 3 | 3536/246 | 0/0 |  |
