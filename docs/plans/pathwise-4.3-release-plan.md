# Pathwise 4.3 — remediation and release tracker

Status: **Audit baseline established; implementation and qualification pending** (2026-11-29).

## Scope and immutable baseline

- Base: `main` at `aaf3e290b401c8684e28b17b48ce2a79e3b069b9`; release baseline 4.2.1.
- [Production feedback PW-01–11](https://github.com/infocyph/infbyte-app-experiment/blob/main/feedbacks/pathwise.md) is authoritative for scope and owner separation. 4.3 is an explicitly approved compatibility-breaking minor release for SFTP modernization, not permission for unrelated API breaks.
- [PHPForge engineering principles](https://github.com/infocyph/PHPForge/blob/main/resources/engineering-principles.md), blob `c1f68be02b22a4d3377b7be91f563b12e7f68955`; all 13 rule families plus EXEC checkpoints apply.
- GitHub tree inventory: 225 files, 109 source PHP files (~587 KB), 49 test/support files. All 109 source files fetched and screened for structure, strict typing and stream/native call sites; focused source review of high-risk boundaries and CI logs. This is not yet exhaustive line-by-line contract or rule compliance verification.
- [Hosted baseline](https://github.com/infocyph/Pathwise/actions/runs/46227166021): 25 jobs, 19 pass, 5 fail, 1 release job skipped. PHPStan 373/375/375 on 8.4/8.5/8.6; Psalm 2575 on each. Both PHP 8.6 QA variants: 458 passed, 1 failed, 3 deprecated, 1613 assertions. Deduplicate findings across PHP versions; counts are diagnostics, not unique defects.
- Historic external storage matrix: 280 storage tuples, 216 historical failures (not 216 Pathwise defects); latest targeted experiment retains SFTP dependency blockers. Exact versions, current provider reproduction and external ownership must be verified before disposition.

## Action register

| ID | Priority | Finding and acceptance | Status |
|---|---|---|---|
| QA-01 | P0 | PHP 8.6 FileOperations::getLineCount (seek(PHP_INT_MAX), key()+1): expected 3, actual 4. Preserve empty, blank, LF/CRLF, terminal/no-terminal newline, local contract and bounded memory. | Hosted quality passed |
| QA-02 | P0 | PHP 8.6 SplFileObject::fgetcsv/fputcsv deprecated in reader and writer; replace with compatible streaming mechanism while preserving lock, seek, append, counts, atomic/remote lifecycle and CSV escaping. Combine with PW-03 where appropriate. | Hosted quality passed |
| QA-03 | P0 | PHPStan 373–375; resolve actual type/control-flow/contract issues and cross-version differences. | Pending |
| QA-04 | P0 | Psalm 2575: 751 missing throws, 569 undefined property fetch, 530 TaintedFile, 88 TaintedSSRF, 80 undefined property assignment, 75 possibly false arguments, 59 missing closure return types; additional categories. Inspect trait-host model and real trust boundaries; no blanket suppressions. | Pending |
| QA-05 | P1 | Composer Runwire ^3.0 (including suggestion and host job), Flysystem versions and dependencies: verify latest stable compatible audited releases; qualify optional Runwire 4.x if approved by compatibility evidence; no production dependency on Runwire. | Pending |
| QA-06 | P1 | Workflow drift: Windows/performance lists only 8.4/8.5, standalone jobs pinned to PHP 8.4, mixed checkout versions and stale 4.1 vs 4.2 benchmark labels. Align PHP 8.4–8.6 matrices, standalone latest supported PHP, latest compatible actions and immediate 4.2.1 baseline, preserving meaningful historical comparisons. Document exceptions; hosted only. | Pending |
| PW-01 | P1 | Stream ownership: StreamTransferHelper::copyLocalFileToPath unconditional fclose; FlysystemHelper::copy and copyDirectory repeat pattern. Audit all producer/consumer close sites, bounded streaming and failure masking; tests for close on success/throw, short write and exact bytes. | Pending |
| PW-02 | P1 | StreamTransferHelper exception factory discards original cause; FsConcern wraps without previous; SafeFileWriter clears handle before sync and deletes staging on failure; archive close flag precedes remote sync. Separate confirmed, failed and uncertain states; explicit recovery, no blind replay, correct hooks and cleanup. | Pending |
| PW-03 | P2 | CSV logical record/count divergence, EOF phantom row hypothesis; reproduce native comparison, retain genuine empty rows, multiline and literal zero. Coordinate QA-02. | Pending |
| PW-04 | P1 | Configured Foundation symlink mapping failure: capture canonical/lexical roots and merged mapping; preserve containment and foreign-target safety. Fix correct owner only. | Pending |
| PW-05 | P1 | StorageFactory registers sftp-v2/sftp2 and composer suggests incorrect league/flysystem-sftp-v2 (historical package league/flysystem-sftp). Retire v2 and aliases with explicit migration diagnostic. Resolve maintained secure SFTP support with verified host-key checks, audited graph, auth and publication contracts; v3 only if secure. No advisory bypass. | Pending |
| PW-06 | P2 | FTP recursive listing/archive manifest: compare native listing, download and expected manifest; assign adapter/fixture vs library. | Pending |
| PW-07 | P1 | GridFS missing chunk/uncertain write: independently reproduce SDK fault, distinguish absent/complete/corrupt staging; no promotion of incomplete data or blind retry. | Pending |
| PW-08 | P2 | WebDAV rewind and transport fault: compare rewindable PUT, auth, redirects and origin fault; avoid global buffering. | Pending |
| PW-09 | P1 | Provider archives and publication/outage: distinguish before/after mutation, validate bytes and destination ownership; no false atomicity. UploadPublicationConcern catch performs remote exists/delete which can itself throw and mask primary exception; inspect move-then-delete settlement, checksum-unavailable contract and cleanup ownership. | Pending |
| PW-10 | P2 | Cross-worker HTTP/business/storage failures: isolate ReqShield/Foundation/Webrick/broker/DB/fixture defects and retain evidence; no false Pathwise attribution. | Pending |
| PW-11 | P1 | Hosted acceptance: regression suite, provider matrix, all 280 storage tuples plus relevant frozen integrations; preserve 2177 routine tuple inventory and exact package evidence. | Pending |
| ARCH-01 | P1 | Shared concern/trait host contracts and forwarding wrappers: inspect DirectoryOperations, FileCompression, SafeFileWriter, UploadProcessor/DownloadProcessor and RunwireScopedConcern. Reduce unnecessary method/class/file count only when simpler and verified, keep real extension seams and public contracts. | Pending |
| ARCH-02 | P1 | Whole-library source audit: path resolution, tenant isolation, archives, native execution, stream handling, transactions, queue, retention, indexing, malware, audit and persistent workers. Review security traces at source-to-sink, not just analyzer output. | Pending |
| DOC-01 | P1 | README, Sphinx, supported provider/versions matrix, breaking-change inventory and migration 4.2.1→4.3, examples and truthful failure/atomicity semantics. Clean temporary release artifacts before finalization. | Pending |

## PHPForge rule checklist (EXEC-01/02/03)

Every row requires evidence on the final revision. Inventory/diagnostic screening is not acceptance. Extend rule-level mapping as implementation changes boundaries; document justified not-applicable rules rather than silently skipping.

| Rule family / selected rulings | Affected boundary and evidence | Status |
|---|---|---|
| CORE-01/02: correctness first, simple framework-agnostic code | Preserve public contracts except approved SFTP changes; no speculative abstraction; production without Runwire | Pending |
| FLOW-02/04/10: fix root causes, PHPForge gates, verify | PHPStan/Psalm/Pest/security/doc checks and artifact-backed findings on hosted head | Failed baseline |
| PERF-01/03/05/07: host throughput and regression budgets | Matched 4.2.1 comparison, representative HTTP concurrency, p95/p99, memory/CPU/FDs, provider streaming; report variance, no threshold weakening | Pending |
| COMPAT-01/02/04: supported runtimes, APIs and examples | PHP 8.4–8.6 stable/lowest, Windows, CSV/line-count behavior and upgrade guide | Failed baseline |
| TYPE-01/02: validate boundaries, explicit types/exceptions | Trait host dependencies, native false/null handling, exception chaining and callback contracts | Failed baseline |
| STRUCT-01–17: cohesion, methods/files, extension contracts | Inspect trait forwarding and real duplication, measure net class/method/file counts, avoid splitting merely to appease analyzers | Pending |
| REQUEST-01–05: request-path work, loading, HTTP/serialization | Upload/download range and chunk contracts, serialized input validation, lazy streaming, Webrick integration | Pending |
| MEM-07/09: iteration and resource lifetime | CSV, copy/extract, hashes, stream ownership, bounded buffers, descriptor cleanup | Pending |
| SEC-01/02/04: safe paths, maintained dependencies, secure identifiers | TaintedFile/SSRF traces, symlinks, archive traversal, native process args, SFTP host-key checks, scan/audit | Pending |
| DATA-01/03–05: external IO, failure and consistency | Flysystem adapters, GridFS, FTP/WebDAV, uncertain publication, queue/transactions and retries | Pending |
| OBS-01/02: events and diagnostics | Hook exactly-once rules, original exception chain, redacted audit and recovery evidence | Pending |
| CONFIG-01/04/06: dependencies and loading | Composer latest compatible stable, no lock tracked, optional adapters/runtime, packaging and configuration docs | Pending |
| OPS-01/07/11: runtime lifecycle, releases and parity | Runwire borrowed scope, cancellation, native subprocess cleanup, hosted runner parity, immutable release verification | Pending |

## Ordered implementation batches

- [x] B00 — Baseline inventory, plan/standards review, failed CI log extraction and tracker initialization (documentation only; no runtime fixes).
- [x] B01 — PHP 8.6 line count + streaming CSV API migration (QA-01/02, PW-03): six hosted quality suites and Windows 8.4/8.5 passed in run 46288149954; provider acceptance pending.
- [ ] B02 — Dependency/workflow normalization: six quality suites, Windows 8.4–8.6, both Runwire host majors, production-only and adapter contracts passed in 46288457761; analysis/performance/stress acceptance pending.
- [ ] B03 — Trait/concern structural root causes (ARCH-01, QA-03/04); B03-A01 submitted: approximately 50 baseline findings targeted; remove dead private writer dispatch helpers, make reader stream ownership explicit, correct exception contracts and validated operand types. Hosted delta pending.
- [ ] B04…Bn — Analyzer remediation in coherent batches (~50–100 affected findings/files where practical, not a fixed quota); source trust boundaries first, then test/benchmark contracts. Track before/after counts, exact files and hosted SHA; repeat until zero.
- [ ] B-S — Stream ownership and publication failure semantics (PW-01/02 and PW-09 cleanup); targeted provider/fault tests before claiming resolution.
- [ ] B-L — Symlink root/config ownership (PW-04); hosted isolated reproduction.
- [ ] B-FTP — Secure SFTP modernization and migration (PW-05), actual dependency qualification before choosing provider.
- [ ] B-R — Provider/SDK investigation and regressions (PW-06–09), exact fault settlement, record external owner separately.
- [ ] B-X — Complete remaining ARCH-02/whole-source rule review and cross-worker ownership (PW-10); resolve review feedback.
- [ ] B-V — All hosted checks green; matched performance and stress; provider qualification and frozen integration acceptance (PW-11); docs/migration (DOC-01); review diff, clean temporary artifacts, release-validation gate and explicit external blockers. Do not merge or publish automatically.

Dependencies between batches may require prioritizing security/stream fixes before analyzer work to avoid churn; record changes to ordering. Each logical batch is one commit with tracker synchronized. Use hosted GitHub workers only; check actual head and job results before advancing. No custom analyzer overrides, vendor patches, disabled security advisory checks, weakened invariants or skipped tests. Any policy-permitted test/benchmark suppression needs exact justification; no blanket source suppression. Do not invent compatibility or label dependency-blocked cases passed.

## Progress ledger

| Batch | Evidence | Result |
|---|---|---|
| B00 | main tree and targeted source reads; run 46227166021 jobs; feedback and principles | Baseline established; no implementation/QA closure |
| B01 | Bounded physical line count; native single-stream reader/writer CSV and mixed I/O; regression cases for blank/empty/multiline/locked remote staging | Functional Pest passed on PHP 8.4 lowest and PHP 8.6 stable (run 46287942577); Pint/Rector correction submitted in B01-QA; final gate pending |

Implementation is underway; no gate is marked passed before hosted evidence. Final release is conditional on secure supported SFTP and Pathwise-owned acceptance, or explicit disposition of external blockers under the approved release plan.

- B01-QA: hosted run [46287942577](https://github.com/infocyph/Pathwise/actions/runs/46287942577) reported passing Pest, with Pint blank-line and Rector redundant null initialization findings. Corrected both without altering assertions or gate configuration. Awaiting rerun.

- B02: B01 functional quality verified on all six PHP configurations and Windows 8.4/8.5 in [46288149954](https://github.com/infocyph/Pathwise/actions/runs/46288149954). Earlier analysis 384 PHPStan / 2588 Psalm (PHP 8.6); resolve new diagnostics and baseline in subsequent batches. PHP 8.4 matched historical 4.1 baseline reported -2.66% RPM; retain failure evidence, do not weaken budget. Adopt immediate published 4.2.1 baseline for the 4.3 gate, same thresholds; all three PHP versions and both Runwire majors are explicitly exercised. Runwire 4.0.1 release and public bridge API checked; compatibility still requires hosted verification. Existing Flysystem and PSR ranges resolve 3.36.0, 3.35.3 (local), 3.0.2 in clean install; avoid raising compatible minimums without reason. SFTP dependencies remain separate PW-05 work. No release gate disabled.

- B03-A01: B02 [46288457761](https://github.com/infocyph/Pathwise/actions/runs/46288457761) passed the six PHP quality suites, all Windows versions and both Runwire host majors. Source-focused analyzer batch targets reader/writer state/type/exception diagnostics and nine confirmed unused private dispatch helpers. No taint suppressions, no public API removals; taint and remaining findings require separate investigation. Baseline B01-QA PHP 8.6: 384 PHPStan / 2588 Psalm. Record measured deltas after hosted rerun; do not claim target count fixed before evidence.

- B02-LATEST: owner requested current dependency versions only, superseding the earlier minimum-version/Runwire 3 compatibility decision. Hosted run [46288793736](https://github.com/infocyph/Pathwise/actions/runs/46288793736) completed with 23 successes, three failed analyzer jobs and two expected/conditional skips; all six quality suites, performance, stress, Windows, production-only and both historical Runwire jobs passed. PHP 8.6 analysis: 378 PHPStan / 2540 Psalm versus 384 / 2588 before B03-A01. Latest stable Composer resolution in that run: Runwire 4.0.1, Flysystem 3.36.0, local 3.35.3, MIME detection 1.17.0, PSR log 3.0.2; optional memory/read-only/path-prefixing adapters 3.31.0. Raise floors to the observed current versions, remove Runwire 3.x support from metadata, docs and hosted matrix, keep PHP 8.4–8.6 runtime coverage and production-only absence of Runwire. PHPForge remains dev-main (no latest tagged release); major action references already track current releases. Secure SFTP and other optional provider versions remain subject to PW-05/PW-11 qualification. Hosted verification pending.

- B03-A02: dependency batch 46341622134 passed all six quality suites, Windows, production-only, Runwire 4.x and adapter contracts; performance/stress were still running at the analysis checkpoint. PHP 8.6 baseline 378 PHPStan / 2540 Psalm unchanged. This batch targets approximately 50 transfer/exception diagnostics and PW-01/PW-02: shared cross-filesystem stream transfer, close only live owned streams after adapter calls, preserve original cause in internal archive/writer exception factories, document Flysystem exceptions and add success/failure regressions. Hosted validation pending; publication state and remote provider acceptance remain open. No gate exemptions or buffering.

- B03-A02-QA: hosted run [46342419340](https://github.com/infocyph/Pathwise/actions/runs/46342419340) passed Pest, adapter contracts, production-only, Runwire 4.x and all Windows jobs, but failed Pint ordered_class_elements. PHP 8.6 analysis: 378 PHPStan / 2662 Psalm, versus 378 / 2540; 54 FlysystemHelper missing-throws findings removed, with newly exposed caller contracts and analyzer typing of closed resources still outstanding. PHP 8.4 matched throughput was -2.98% against the unchanged 2% budget. Correct helper method order, explicitly model potentially adapter-closed resources, use a real Throwable contract in place of unsupported generic throws and type the regression callbacks. Preserve all functional tests and thresholds. Rerun pending; performance investigation and propagated exception remediation remain open.

- B03-A03: previous hosted run [46342873325](https://github.com/infocyph/Pathwise/actions/runs/46342873325) completed with 21 successes, four failures (three analysis jobs and PHP 8.6 matched performance), and two conditional skips. PHPStan 376/378/378, Psalm 2658 on all versions. This batch closes the remaining identified context-routed cross-filesystem stream double-close path and preserves the remote append copy failure cause. Extend the existing close-on-success/close-on-failure regression to instance-scoped routing with both adapter ownership variants. Hosted validation pending; PW-01/02 remain open for the broader lifecycle and provider sweep. No analyzer exemptions or gate changes.

- B03-A03-QA: hosted run [46344863486](https://github.com/infocyph/Pathwise/actions/runs/46344863486) passed Pest on the inspected PHP 8.6 stable job, Windows 8.4–8.6, production-only, Runwire and optional adapter checks. All six QA jobs failed; the inspected log identifies PHPCS unused test-factory parameter. Remove the unused parameter (the factory does not consume configuration); assertions and production code unchanged. PHP 8.6 analysis: 378 PHPStan / 2659 Psalm; performance/stress still running at checkpoint. Hosted rerun pending.

- B03-A04: B03-A03-QA hosted run [46345465765](https://github.com/infocyph/Pathwise/actions/runs/46345465765) passed all six PHP quality jobs before the next batch. Remaining analysis/performance acceptance is not inferred from functional success. Fix adapter-closed owned streams in uploaded-file fallback and chunk assembly, preserve original exceptions for incoming-file copy and chunk manifest encoding, and exercise both adapter stream ownership variants through the mounted chunk finalization regression. Hosted validation pending; broader publication state and provider qualification remain open. No thresholds, skip policies or public signatures changed.

- B03-A05: B03-A04 [46345696364](https://github.com/infocyph/Pathwise/actions/runs/46345696364) completed with 22 successes, three analysis failures and two conditional skips; all matched performance and stress jobs passed. PHP 8.6: 378 PHPStan / 2658 Psalm. Guard the remaining identified adapter-owned stream close paths in directory ZIP persistence, directory extraction and FileCompression remote extraction; retain localization causes and remove failed archive localization staging. Extend the existing ownership regression to archive creation/extraction with adapters that leave streams open or close on success/failure. Hosted validation pending. PW-01/02/09 remain open for publication state, rollback and provider qualification; no gate or public signature changes.

- B03-A06: B03-A05 hosted [46347476555](https://github.com/infocyph/Pathwise/actions/runs/46347476555) passed all six quality suites, Windows, production-only, optional adapter and Runwire checks; PHP 8.6 analysis remains 378 PHPStan / 2658 Psalm. Matched performance/stress pending at checkpoint. Retain terminal writer/archive publication failure on the originating instance; rethrow on repeat close/save or reopen/write, retain owned staging until destruction, never automatically replay uncertain remote mutation. Exercise before/after mutation faults, exact destination state, original exception and hook counts. Document recovery by independent reconciliation and fresh operation from original input. Provider-specific settlement and remaining PW-02/PW-09 acceptance pending; no public signatures or gates changed.

- B03-A06-QA: hosted [46347851572](https://github.com/infocyph/Pathwise/actions/runs/46347851572) passed Pest, PHPCS, Rector, Windows, optional adapter and production contracts; all six quality jobs failed Pint (constructor brace/empty-body style and blank line before try). PHP 8.6 analysis 378 PHPStan / 2663 Psalm. Normalize identified formatting only; rerun pending. No gate changes.

- B03-A06-QA2: [46348422930](https://github.com/infocyph/Pathwise/actions/runs/46348422930) removed the runtime concern Pint issue; SafeFileWriter empty constructor style remained. Use the same multiline promoted-parameter form as QueueReservation; no runtime or gate changes. Hosted validation pending.
