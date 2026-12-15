# Changelog

## [Unreleased]

## [1.2.2] - 2026-12-15

### Changed
- [#188] The nightly bindingtester workflow no longer configures tenant mode
  itself; it waits for the `fdb-config` healthcheck, like the ci.yml e2e job.
  The entrypoint already configures tenant mode before writing the sentinel
  the healthcheck requires, so the duplicate retry loop could only drift.
- [#173] `docker/fdb/start-fdb.sh` now validates the `hostname -i` public
  address (empty or multiple addresses fail with a clear message), creates
  the directory of a custom `FDB_BG_URL=file:///...` path and rejects other
  URLs, documents that host networking is unsupported, and the
  `silently ignored` wording is corrected to `ignored with a warning` in
  the script and `docs/blob-granules.md`.
- [#191] `composer.json` now states that `ext-ffi` is required for the native
  FoundationDB client bindings, while the pure-PHP Tuple and Subspace subset
  works without the extension. `ext-ffi` therefore stays a suggestion with a
  clearer message instead of a hard requirement, and the README and the
  getting-started guide document the split. `ext-gmp` stays optional, as before.
- [#198] `rector.php` uses `withPhpSets()` instead of the deprecated
  `LevelSetList::UP_TO_PHP_82` set, so Rector runs without deprecation warnings.
  The resolved PHP level comes from `composer.json` (`>=8.2`); the applied rule
  sets are unchanged.
- [#189] The FDB port numbers have a single source: the five `FDB_*_CONTAINER_PORT`
  values in `.env`. `docker-compose.yml` reads them for each service's `FDB_PORT`,
  the port-mapping target and default, and the coordinator string, so changing a port
  in one place updates the service env, the host mapping and the cluster string
  together. `bin/host-cluster-file.sh` prints the host-side cluster file from the
  same values for host-side test runs.

### Fixed
- [#205] `LintPreflightExecutionTest` executes `bin/lint.sh` against a
  scratch stub `vendor/` tree with stub lint tools: removing any of the
  four preflight entries now fails CI at the guard instead of passing
  unnoticed. Each removal was mutation-checked.
- [#178] `DatabaseCleanupTrait` bounds the per-test cleanup: a 1-second-
  timeout availability probe (30 s max) runs before the clear, and the
  clear itself uses a 5-second transaction timeout with one retry outside
  the unbounded `transact()` loop. A recovering cluster now fails the test
  fast with a clear message instead of hanging the suite; the healthy path
  is unchanged.

- [#175] The compose stack now runs an `fdb-blob-worker` process (process
  class `blob_worker`, port `FDB_BLOB_WORKER_CONTAINER_PORT`), so the blob
  manager recruits a worker and `BlobGranuleTest`'s read/summarize tests
  execute their success paths with meaningful assertions (non-empty
  results, loader observed) instead of always skipping. The php service
  mounts the blob store read-only for the loader. Suite skips on the
  documented stack drop from 6 to 4.

- [#172] The compose FDB healthchecks no longer pass on an empty trace log or
  a blob-manager crash loop other than `backup_invalid_url`: each per-service
  check now requires a trace file, a live `fdbserver`, and no fatal
  `BlobManagerDied` (except the benign `worker_removed`) in the newest trace,
  and the `fdb-config` check also fails closed when `status json` reports
  `blob_worker_missing` (a failed status call fails the check too). Zero TPS
  without that flag is not grepped; triage it with a separate
  `fdbcli --exec 'status json'` read.

- [#177] `RebootWorkerTest` finds the storage address from live cluster
  status via the admin API; the dead client-status branch, the unbounded
  `fdbcli` fallback and the hard-coded `172.19.0.5:4510` / `FDB_REBOOT_TEST_IP`
  fallbacks are gone (also from `ci.yml`). A missing storage process now
  fails with a clear precondition message before any reboot.

- [#174] `BlobGranuleTest` cleanup hardening: `setUp()` clears leftover
  blob-range metadata with system-immediate priority before the trait setUp
  (whose normal-priority `clearAll()` would stall on a throttled cluster),
  so an interrupted run recovers; cleanup failures are logged to STDERR and
  the `\xff\x02/blobRange/` range is asserted empty after every clear. This
  corrects the #160 entry: the clear removes the whole range, not only the
  metadata the test creates (safe only on the dedicated compose cluster).
  The blob manager vs blob workers wording is corrected in
  `docs/blob-granules.md`.
- [#171] The cluster wait loops and the `fdb-config` healthcheck now match the
  whole healthy sentence `The database is available.` including its trailing
  period (`grep -qxF`), so a degraded cluster ("available, but has issues")
  no longer passes as healthy. Sites: `docker-compose.yml` (wait loop and
  healthcheck) and both workflow availability waits.
- [#184] The `php` compose entrypoint now fails with a clear message naming
  `HOST_UID`/`HOST_GID` when it cannot write `/app/fdb.cluster`, instead of
  starting a container without a cluster file when the service UID/GID does
  not match the bind-mount owner.
- [#182] `bin/lint.sh` preflight now checks all three PHP tool binaries
  (`php-cs-fixer`, `rector`, `phpstan`) plus `vendor/autoload.php`, and fails
  before any tool runs with the actionable `composer install` message when
  any of them is missing, instead of failing halfway through a step.
- [#192] The Unit suite now passes on a PHP build without `ext-gmp`: the
  GMP-dependent tuple cases (PHP_INT_MIN round-trip and data set, the
  PHP_INT_MIN comparison, and the whole boundary-integer class) skip with a
  clear message instead of erroring, following the existing skip in
  `TupleCompareTest`. The GMP-enabled path is unchanged.
- [#200] `ComposeFdbPortSingleSourceTest` hides `.env.worktree` for the duration
  of its runs, so the host-cluster tests also pass inside a worktree created by
  `bin/worktree.sh`. The random host ports written there previously leaked into
  `bin/host-cluster-file.sh` output and failed three tests locally, while CI
  (no such file) stayed green.

### Security
- [#180] The three CI jobs now verify the FoundationDB client `.deb` against
  the SHA-256 pinned in `.fdb-client.env` (single source next to
  `.lint-tools.env`) before `dpkg -i`, and each install block starts with
  `set -euo pipefail`. A wrong checksum aborts the job without installing.

## [1.2.1] - 2026-11-06

### Changed
- [#167] `AGENTS.md`, `README.md` and `composer.json` describe `ext-gmp` consistently as
  optional and only required for arbitrary-precision integers in the tuple layer. The
  `NativeClientPartialInitTest` comment no longer claims CI has no real `libfdb_c`; the
  stub keeps the singleton lookup independent of whether one is installed.
- [#166] The five FDB services in `docker-compose.yml` share YAML anchors for the image,
  coordinator string, environment, entrypoint, restart policy, healthcheck and common
  volumes, so the coordinator string has a single source of truth and `fdb-config` and
  `php` write it from `FDB_CLUSTER_FILE_CONTENTS` instead of hardcoding it. The e2e CI job
  uses the `docker compose` plugin instead of installing the legacy `docker-compose`
  binary, and its redundant tenant-mode step is gone because the `fdb-config` entrypoint
  already configures tenant mode; the job now waits for that service's healthcheck before
  running the tests.
- [#164] PHPStan analyses for the PHP 8.2 package floor (`phpVersion: 80200`) instead of
  8.4, so functions added in PHP 8.3/8.4 are no longer accepted by analysis. The 73
  false positives from the PHP <= 8.3 FFI reflection stubs are recorded in
  `phpstan-baseline.neon` with an explanation next to `phpstan.neon`; the wrappers get
  no null handling because `FFI::new()`, `FFI::cast()` and `FFI::type()` never return
  null. The CI unit matrix installs `libfdb_c` for every PHP version, so the real-library
  test also runs on 8.2.

### Fixed
- [#165] `NativeClient` selects the pthread/dl libraries per platform instead of
  loading `libpthread.so.0` and `libdl.so.2` on every OS. macOS uses the
  `libSystem.B.dylib` symbols and the default client soname is
  `libfdb_c.dylib`, so `NativeClient::getInstance()` works on macOS again. The
  library-path test now honours `FDB_LIBRARY_PATH` first and probes the common
  macOS `.dylib` and Linux `lib64` locations, and it restores an ambient
  `FDB_LIBRARY_PATH` after each test instead of unsetting it.
- [#161] The `php` compose service runs as the host user (`HOST_UID:HOST_GID`, default
  `1000:1000`, `HOME=/tmp`), so `.php-cs-fixer.cache`, `.phpunit.cache`, `composer.lock`
  and `vendor/` written in the container belong to the host user and host-side `bin/lint.sh`
  keeps working after `make cs` / `make test-unit`. `bin/worktree.sh` and the nightly
  binding tester workflow export the real UID/GID; a non-1000 user who starts compose
  directly must export them. The `php` service no longer mounts the FDB-only
  `fdb-blobs` volume. Upgrade note: a checkout or worktree created before this change can
  still contain root-owned caches/`vendor/` and an old `.env.worktree` without
  `HOST_UID`/`HOST_GID`; see `README.md` for the one-time cleanup.
- [#163] `bin/lint.sh` is portable and fails fast: it checks `.lint-tools.env` and `vendor/`
  before running anything, replaces the BSD-incompatible `xargs -0 -r` pipelines with bash
  loops that keep a failure from being masked by a later file, and prints platform-aware
  install hints (Linux x86_64, macOS/Homebrew, other platforms via the release assets).
- [#159] The five FDB services in `docker-compose.yml` use `restart: unless-stopped`, so
  the worker that `RebootWorkerTest` intentionally reboots comes back and repeated
  `make test` / `make test-integration` runs leave the compose cluster healthy. A failed
  `rebootWorker()` now fails the test instead of passing with fewer assertions, and the
  post-reboot check waits (bounded) for the cluster to become available again.
- [#160] `docker-compose.yml` gives the blob manager a shared `file:///var/fdb/blobs/`
  store (`fdb-blobs` volume, `--knob-bg_url` in `docker/fdb/start-fdb.sh`) and an
  FDB healthcheck that fails on `Error="backup_invalid_url"`, so the blob manager
  no longer crash-loops and `make test` / `make test-integration` no longer hang.
  `BlobGranuleTest` clears the blob-range metadata it creates after every test,
  so the no-worker cluster does not stay throttled to zero TPS after the suite.

### Security
- [#162] The CI `lint` job and the install commands printed by `bin/lint.sh` download
  shellcheck, hadolint and actionlint to a temporary file, verify its SHA-256 and only then
  extract or install it. The install steps use `set -euo pipefail`, `$HOME/.local/bin` is
  added to `$GITHUB_PATH` once, and the versions and checksums live in the tracked
  `.lint-tools.env` instead of being repeated in the workflow, script and docs.

## [1.2.0] - 2026-11-06

### Added
- [#125] `bin/lint.sh` is the single lint entry point (PHP-CS-Fixer, Rector dry run, PHPStan, shellcheck, hadolint; `--fix` runs Rector and PHP-CS-Fixer first). `composer lint`, `composer lint:fix`, `make lint`, `make lint-fix` and the CI `lint` job call it; `composer cs`, `phpstan` and `rector` still work.
- [#119] Development process documentation: `docs/workflow.md` (issue, worktree, review, PR,
  merge) and `docs/release-workflow.md`, `AGENTS.md` with the project commands (`CLAUDE.md`
  now only imports it), worktree scripts under `bin/`, issue forms, a pull request template and
  Dependabot configuration for Composer and GitHub Actions.
- [#119] `release.yml` workflow: pushing a `v*` tag creates the GitHub Release with the notes taken
  from the matching `CHANGELOG.md` section.

### Changed
- [#149] The CI `lint` job runs on PHP 8.2 instead of 8.4, matching the project minimum
  (`php: >=8.2` and `config.platform.php` 8.2.0). This removes the PHP-CS-Fixer
  minimum-version warning and checks the formatter against the oldest supported syntax.
- [#147] `bin/lint.sh` runs `actionlint` 1.7.7 over `.github/workflows/*.yml`, including
  shellcheck inside `run:` blocks, so workflow defects are caught before a push. The preflight
  names the CI version and install command, the CI `lint` job installs the pinned release, and
  `AGENTS.md`, `README.md` and `make help` name the tool.
- [#144] `bin/lint.sh` checks for `shellcheck` 0.11.0 and `hadolint` 2.12.0 before running
  any check and fails with the release link and the CI install command when a tool is missing
  or older; `AGENTS.md` and `README.md` name both tools and versions, and `make help`
  names both tools.
- [#129] Coding standard: PHP_CodeSniffer (`phpcs` / `phpcbf`) is replaced by PHP-CS-Fixer,
  following the organization lint standard. `.php-cs-fixer.dist.php` keeps the old rules
  (`@PER-CS2x0`, strict types, sorted and unused imports, trailing array commas and the null
  coalesce operator); `bin/lint.sh` runs `php-cs-fixer fix --dry-run --diff`, `composer cs`
  and `composer cs-fix` wrap the new tool, and `phpcs.xml.dist`, `squizlabs/php_codesniffer`
  and `slevomat/coding-standard` are removed.
- [#119] CI: documentation-only pull requests run only the fast docs checks; the `ci-ok` job
  aggregates the results. CI now also runs on pushes to `master` and no longer on tags.
- [#119] `docker-compose.yml`: host ports are variables with the old defaults (`FDB_COORD_1_PORT`
  4500, `FDB_COORD_2_PORT` 4501, `FDB_COORD_3_PORT` 4502, `FDB_SERVER_1_PORT` 4510,
  `FDB_SERVER_2_PORT` 4511), so that several worktrees can run side by side.
- [#127] `tests/bindingtester/run.sh` builds `COMPARE_ARGS` once instead of twice, and
  `rector.php` no longer skips `StaticCallOnNonStaticToInstanceCallRector`, which Rector 2.6
  deprecated and no longer registers (the skip only printed a warning on every run).

### Removed
- [#128] CI: the redundant `check-actor` job is removed, together with the
  `actions/github-script` dependency; `lint`, `unit-tests`, `e2e-tests` and `ci-ok` no longer
  depend on it. Pull requests from forks need a maintainer's approval before workflows run
  (repository setting), which makes the actor check unnecessary.

### Fixed
- [#145] `bin/worktree-done.sh` replaces the `A && B || C` one-liner with an explicit `if`, so
  shellcheck 0.10 (shipped by some distributions) no longer reports SC2015; the shared
  `crazy-goat/.github` standard is fixed in the same way.
- [#138] `make test`, `make test-unit` and `make test-integration` call `vendor/bin/phpunit`
  directly instead of going through Composer, so the 300 s default `process-timeout` no longer
  kills the suite before it finishes. `composer test`, `composer test:unit` and
  `composer test:integration` are unchanged.
- [#139] `docker-compose.yml`: the `fdb-config` job retries the initial cluster configuration,
  waits for `The database is available` and fails after 120 s instead of silently continuing,
  and configures `tenant_mode=optional_experimental` (retried until `Configuration changed`,
  failing after 120 s), so the developer stack runs the tenant and blob-granule integration
  tests like CI. The job writes a sentinel after tenant mode is configured and exposes a
  healthcheck that requires it, and the `php` service waits for that healthcheck, so `make test`
  no longer races the cluster setup.
- [#150] Composer dependency resolution targets PHP 8.2.0 (`config.platform`), so a
  worktree installed on a PHP 8.4+ host produces a `vendor/` tree that also runs in the
  PHP 8.2 `php` container.
- [#119] Makefile targets `fdb-status` and `fdb-cli` use the existing `fdb-config`
  service instead of the missing `fdb` service.
- [#126] The nightly `Binding tester` workflow waits for `The database is available` (the old
  `grep available` also matched `unavailable`), retries `configure tenant_mode=optional_experimental`
  until it succeeds instead of hiding the failure with `|| true`, reports the real elapsed time and
  fails the job after 120 s. It also installs the Composer dependencies in the `php` container,
  which the suites need (`vendor/autoload.php` was missing), and `composer.json` maps the
  `Tests\BindingTester` namespace to `tests/bindingtester/` (the directory name is lowercase, so
  the classes were not found on case-sensitive file systems).
- [#132] CI `e2e-tests` job: the cluster wait loop matches `The database is available` (the old
  `grep available` also matched `unavailable`) and fails the job after 120 s, and the
  `configure tenant_mode=optional_experimental` step is retried until it prints
  `Configuration changed` (fails after 120 s). The "Create cluster file" step quotes its
  variables, so `actionlint` is clean.

## [1.1.0] - 2026-09-09

### Added
- [#115] Chunked values: transparent handling of single values above the
  100,000 B per-value limit, split into ordered chunks under a dedicated
  `\x00`-namespaced key space. `Transaction::setValueChunked(string|KeyConvertible
  $key, string $value, int $chunkSize = 100000)` (atomic single-transaction
  write with stale-chunk clearing, capped at 8,000,000 B with the new
  `CrazyGoat\FoundationDB\ChunkedValueTooLargeException` above the cap),
  `Database::setValueChunked(..., bool $atomic = true)` (atomic mode via
  `transact()`, or `atomic: false` — generation scheme: budget-sized chunk
  groups across multiple transactions plus an atomic metadata swap, no size
  cap, self-cleaning orphaned chunks), `ReadTransaction::getValueChunked()`
  (one range read per active generation; `null` for a missing key, `""` for
  an empty value, the new `CrazyGoat\FoundationDB\ChunkedValueCorruptedException`
  on malformed metadata or mismatched chunk data; snapshot reads supported)
  and `Transaction::deleteValueChunked()` / `Database::deleteValueChunked()`
  (one range clear removes meta, all chunks and all generations). Key-space
  layout owned by the `@internal Chunk\ChunkKeyCodec` (magic-signed metadata
  record `FDBCK1` + total length + chunk count + generation). Unit tests
  (`tests/Unit/ChunkKeyCodecTest.php`) verify the storage-format invariants;
  integration tests in `tests/Integration/ChunkedValuesTest.php`; documented
  in `docs/chunked-values.md`.

- [#116] Batch write helpers with up-front mutation-budget accounting:
  `Transaction::setBatch(iterable $pairs)` (queues `[key, value]` pairs —
  `string` or `KeyConvertible` keys — into the current transaction; the
  total key+value size is validated against FoundationDB's 10,000,000 B
  per-transaction mutation budget *before* any mutation is queued, throwing
  the new `CrazyGoat\FoundationDB\BatchTooLargeException` (public readonly
  `batchSize` / `maxBatchSize`) at the call site instead of an opaque
  server-side error during commit) and `Database::setBatch(iterable $pairs,
  bool $split = false)` (single-transaction mode with retries via
  `transact()`, or `split: true` mode that groups entries under the new
  `MutationBudget::SPLIT_TARGET_BYTES` (8,000,000 B) and commits each group
  in its own retried transaction — per-key atomicity, no cross-key snapshot
  consistency, documented). The shared `MutationBudget` accounting class is
  `@internal`; generator-backed `iterable` input is consumed lazily.
  Integration tests in `tests/Integration/SetBatchTest.php`; documented in
  `docs/batch-writes.md`.

## [1.0.0] - 2026-09-09

### Added
- [#93] Blob granule range-management API. Database level (`Database`):
  `blobbifyRange()`, `blobbifyRangeBlocking()`, `unblobbifyRange()`,
  `listBlobbifiedRanges()`, `verifyBlobRange()`, `flushBlobRange()`,
  `purgeBlobGranules()` and `waitPurgeGranulesComplete()` (backed by the
  `fdb_database_blobbify_range*` / `unblobbify_range` /
  `list_blobbified_ranges` / `verify_blob_range` / `flush_blob_range` /
  `purge_blob_granules` / `wait_purge_granules_complete` symbols), plus the
  `Database::LATEST_VERSION` (`-2`) version sentinel. Tenant level
  (`Tenant`): the same eight operations backed by the `fdb_tenant_*`
  equivalents. Transaction level (`ReadTransaction`): `getBlobGranuleRanges()`
  (backed by `fdb_transaction_get_blob_granule_ranges`). Range results are
  returned as the new `CrazyGoat\FoundationDB\KeyRange` value object via the
  new `Future\FutureKeyRangeArray` future (bound
  `fdb_future_get_keyrange_array`); the FDB `FDBKeyRange` layout is declared
  packed in the FFI header. The docker-compose test cluster is configured
  with `blob_granules_enabled=1` and the lifecycle is covered by
  `tests/Integration/BlobGranuleTest.php`; documented in
  `docs/blob-granules.md`. Direct granule reads
  (`fdb_transaction_read_blob_granules` + `FDBReadBlobGranuleContext`) and
  the summarize/parse-file family remain unbound (follow-ups on #93).

- [#93] Blob granule API, part 2: granule reads and summaries. Transaction
  level (`ReadTransaction`): `readBlobGranules()` (backed by
  `fdb_transaction_read_blob_granules` — a synchronous `FDBResult` call,
  read via the newly bound `fdb_result_get_keyvalue_array` /
  `fdb_result_destroy`) with file data fetched through the new
  `CrazyGoat\FoundationDB\BlobGranuleLoader` interface wired into the
  `FDBReadBlobGranuleContext` callbacks by
  `CrazyGoat\FoundationDB\BlobGranuleReadContext` (including the
  `debugNoMaterialize` test mode and `granuleParallelism`), and
  `summarizeBlobGranules()` (backed by
  `fdb_transaction_summarize_blob_granules` + the newly bound
  `fdb_future_get_granule_summary_array`, with the packed `FDBGranuleSummary`
  struct declared) returning the new `BlobGranuleSummary` value object via
  the new `Future\FutureGranuleSummaryArray` future. Integration tests
  extended in `tests/Integration/BlobGranuleTest.php` (loader validation,
  debug read request, summary shape; full materialization skips on clusters
  without a granule blob store); `docs/blob-granules.md` updated. The
  parse-file family (`fdb_readbg_parse_*`,
  `fdb_future_readbg_get_descriptions`) remains unbound as a tool-only
  follow-up on #93.

### Security
- [#49] The FoundationDB client library can now be loaded from a pinned
  absolute path via the `FDB_LIBRARY_PATH` environment variable, instead of
  the bare soname (`libfdb_c.so`) resolved through the dynamic linker search
  path — which was subject to library search-path hijacking. Configured
  paths must be absolute; relative paths are rejected with an
  `InvalidArgumentException`. See the README ("Pinning the client library
  path") for details.

### Fixed
- [#96] The tuple layer now emits the canonical encoding for boundary
  integers: values with a magnitude at or above `2^64-1` use the
  `POS_BIGINT`/`NEG_BIGINT` forms instead of the fixed-width 8-byte codes
  (which remain spec-valid but are not byte-identical to the Python/Java
  bindings — found by the upstream binding tester). Covered by
  `tests/Unit/Tuple/TupleBoundaryIntTest.php`.
- [#55] Minor lifecycle and hygiene issues: the `libfdb_c.so` handle
  returned by `dlopen()` is now closed via `dlclose()` in
  `NativeClient::stopNetwork()`; `Database::clearAll()` clears from the
  zero-length key (`""`) instead of `"\x00"` so an empty key is included;
  `FoundationDB::closeAllDatabases()` is called from `stopNetwork()` so
  `fdb_database_destroy()` always runs before `fdb_stop_network()`;
  `Snapshot::$parentTransaction` is documented as a GC anchor.

### Added
- [#92] Non-blocking future support: `Future::awaitAll()` resolves N futures
  with a single grouped wait (all requests in flight at once — total latency
  of the slowest future instead of the sum of all of them, results and errors
  resolved in input order); `Future::onReady()` registers a completion hook
  that always runs on the PHP thread (never on the FDB network thread); and
  `RangeResult` iteration now prefetches the next page before the consumer
  finishes the current one, removing one round trip of latency per page of a
  range scan. The awaitAll/poll model and its limits (no
  `fdb_future_set_callback` binding yet, no Fiber suspension) are documented
  in `docs/advanced.md`. Covered by
  `tests/Unit/FutureAwaitAllTest.php` and
  `tests/Unit/RangeResultTest.php`.
- [#96] Upstream FoundationDB binding tester support: a PHP stack machine
  driver (`tests/bindingtester/tester.php`) implementing the upstream
  protocol (API operations, tuple operations, directory layer extension,
  unit-test hook), the vendored upstream Python harness
  (`tests/bindingtester/upstream/`), a runner for the `tuple`, `api` and
  `directory` suites (`tests/bindingtester/run.sh`,
  `composer test:bindingtester`, `make bindingtester`), Python FDB bindings
  in the PHP Docker image, a nightly CI workflow
  (`.github/workflows/bindingtester.yml`) and `docs/bindingtester.md`.
- [#97] Disaster-recovery C API bindings in `AdminClient`:
  `createSnapshot(string $uid, string $snapCommand)` (backed by
  `fdb_database_create_snapshot`, the `fdbcli snapshot` entry point; the UID
  must be exactly 32 hexadecimal characters and the command printable ASCII,
  validated before the FFI call) and
  `forceRecoveryWithDataLoss(string $dcId)` (backed by
  `fdb_database_force_recovery_with_data_loss`, the
  `fdbcli force_recovery_with_data_loss <dcid>` entry point — data loss is
  in the name).
### Changed
- [#97] `AdminClient::forceRecovery()` is reimplemented on top of
  `fdb_database_force_recovery_with_data_loss()` and no longer throws
  `\LogicException` — it is now a working alias of
  `forceRecoveryWithDataLoss()`. This removes the last attempted
  special-key write for an operation that the special-key space never
  supported (`special_keys_no_module_found`). Destructive happy-path
  coverage lives in `tests/Integration/AdminDestructiveOperationsTest.php`,
  skipped unless `FDB_ENABLE_DESTRUCTIVE_ADMIN_TESTS=1`.
### Added
- [#94] Client/cluster introspection: `FoundationDB::getClientVersion()`
  (backed by `fdb_get_client_version`, the version/build of the loaded
  `libfdb_c`), `Database::getServerProtocol()` (backed by
  `fdb_database_get_server_protocol` through the new
  `CrazyGoat\FoundationDB\Future\FutureUInt64` future type and the newly
  bound `fdb_future_get_uint64` accessor), and
  `FoundationDB::onNetworkThreadCompletion(callable)` for flushing
  traces/metrics at shutdown. For safety the completion hook is invoked on
  the PHP main thread from `NativeClient::stopNetwork()` after the network
  thread has been joined — PHP is never executed on the FDB network thread.
  Unit tests in `tests/Unit/FutureUInt64Test.php` and
  `tests/Unit/NativeClientCompletionHookTest.php`; integration tests in
  `tests/Integration/DatabaseMonitoringTest.php` and
  `tests/Integration/NetworkLifecycleTest.php`; `docs/advanced.md` updated.
- [#91] `ReadTransaction::getMappedRange()` — single-round-trip index lookups
  backed by `fdb_transaction_get_mapped_range` and
  `fdb_future_get_mappedkeyvalue_array` (the latter through the new
  `CrazyGoat\FoundationDB\Future\FutureMappedKeyValueArray` future type).
  Each resolved index row is returned as a `MappedKeyValue` pairing the index
  key/value with the list of records described by the mapper tuple template
  (`{K[N]}`, `{V[N]}`, and the `{...}` range descriptor that must be the last
  element). Only available on non-snapshot (read-your-writes) reads — calling
  it on a `Snapshot` throws a `LogicException`. The FFI layer also corrects
  the `FDBMappedKeyValue` memory layout: the native reply stores either a
  point lookup or a range lookup per row (selected by a variant index at
  offset 104), which the public `fdb_c.h` declaration does not model.
  Integration tests in `tests/Integration/MappedRangeTest.php`;
  `docs/range-reads.md` updated with the mapper syntax.
- [#90] `ReadTransaction::getTotalCost()` and
  `ReadTransaction::getTagThrottledDuration()` (backed by
  `fdb_transaction_get_total_cost` and
  `fdb_transaction_get_tag_throttled_duration`), exposing the transaction
  introspection needed to reason about cost-based and tag throttling. The
  latter resolves to a double, so `fdb_future_get_double` was bound through
  the new `CrazyGoat\FoundationDB\Future\FutureDouble` future type. Both
  methods are available on `Transaction` and `Snapshot`. Unit tests in
  `tests/Unit/FutureDoubleTest.php`; integration tests in
  `tests/Integration/TransactionIntrospectionTest.php`;
  `docs/transactions.md` updated.
- [#98] Bound `fdb_future_get_bool`, the result accessor for boolean-resolving
  futures, through the new `CrazyGoat\FoundationDB\Future\FutureBool` future
  type (a prerequisite for the blob granule API). Also added
  `Future::isError(): bool`, letting a ready future be checked for failure
  without calling `fdb_future_get_error` and branching on the code —
  implemented via `fdb_future_get_error() != 0`, because `fdb_future_is_error`
  is a removed-API stub in `fdb_c.h` for API versions >= 23 and calling it on
  a modern `libfdb_c` aborts the process. Unit tests in
  `tests/Unit/FutureBoolTest.php` exercise the real `Future` code paths
  against a compiled stub of `libfdb_c`; integration tests in
  `tests/Integration/FutureErrorTest.php` verify `isError()` against a live
  cluster (a conflicting commit resolves to the error state).
- [#95] `Transaction::getConflictingKeyRanges()` and
  `Transaction::getConflictingKeys()`. After a `not_committed` (1020) error,
  and with `TransactionOptions::setReportConflictingKeys()` enabled, the
  conflicting ranges that caused the conflict can now be read without knowing
  the `\xff\xff/transaction/conflicting_keys/` special-key-space layout by
  hand. `getConflictingKeyRanges()` pairs the `1`/`0` start/end markers into
  `list<array{begin: string, end: string}>`; `getConflictingKeys()` returns the
  raw special-key rows with the prefix stripped. Calling either method without
  the option enabled throws a `LogicException`. Integration test in
  `tests/Integration/ConflictingKeysTest.php`; documented in
  `docs/error-handling.md`.
- [#89] Added the missing atomic operation shortcuts:
  `Transaction::appendIfFits()` plus new Database-level autocommit wrappers
  `byteMin()`, `byteMax()`, `appendIfFits()`, `setVersionstampedKey()` and
  `setVersionstampedValue()`, so the Database API now covers the same set of
  atomic operations as `Transaction`. Integration tests added in
  `tests/Integration/DatabaseConvenienceTest.php`; `docs/atomic-operations.md`
  updated.

### Fixed
- [#43] `AdminClient` now validates every caller-supplied input against a
  fixed-byte allow-list at the PHP trust boundary, replacing the previous
  behaviour of splicing raw caller input directly into privileged Special
  Keys (`\xff\xff/management/tenant/map/<name>`,
  `\xff\xff/management/excluded/<addr>`,
  `\xff\xff/management/force_recovery`, `\xff\xff/configuration/redundancy`,
  `\xff\xff/configuration/storage`). Six admin methods are gated
  (`createTenant`, `deleteTenant`, `excludeServer`, `includeServer`,
  `rebootWorker`, `configure`, `forceRecovery`):

  | Method            | Validated input                  | Allow-list                       | Max length | On violation                                |
  |-------------------|----------------------------------|----------------------------------|------------|---------------------------------------------|
  | `createTenant`    | tenant name                      | `[A-Za-z0-9._-]`, start alnum    | 256 bytes  | `\InvalidArgumentException` (sync)          |
  | `deleteTenant`    | tenant name                      | `[A-Za-z0-9._-]`, start alnum    | 256 bytes  | `\InvalidArgumentException` (sync)          |
  | `excludeServer`   | server address (host:port)       | `[A-Za-z0-9._:-]`                | 256 bytes  | `\InvalidArgumentException` (sync)          |
  | `includeServer`   | server address (host:port)       | `[A-Za-z0-9._:-]`                | 256 bytes  | `\InvalidArgumentException` (sync)          |
  | `rebootWorker`    | server address                   | `[A-Za-z0-9._:-]`                | 256 bytes  | `\InvalidArgumentException` (sync)          |
  | `configure`       | 1 or 2 whitespace-split tokens   | `[A-Za-z0-9_-]` per token        | 64 bytes   | `\InvalidArgumentException` (sync)          |
  | `forceRecovery`   | dcId                             | `[A-Za-z0-9_-]`                  | 64 bytes   | `\InvalidArgumentException` (sync)          |

  Previously, a tenant name containing `/` would silently write into
  `\xff\xff/management/tenant/map/foo/bar` instead of the intended tenant
  key, a server address like `127.0.0.1/24` would silently produce the
  Special Key `\xff\xff/management/excluded/127.0.0.1/24`, and
  `configure()` accepted any whitespace-split string with no token
  validation. The fix routes every caller-supplied identifier through
  private static helpers (`AdminClient::validateTenantName`,
  `validateAddress`, `validateToken`, `parseConfiguration`) that throw
  `\InvalidArgumentException` with a printable rendering of the offending
  input before any transaction begins — so a malformed input can no longer
  reach FDB, and the failure surfaces at the call site instead of as an
  opaque commit-time error. Bounds checks are documented in the
  `AdminClient` class-level doc-block and in `docs/admin.md`; the
  pure-validation logic is covered by 47 cases in
  `tests/Unit/AdminClientInputValidationTest.php`; transactional happy and
  rejection paths are covered by 27 cases in
  `tests/Integration/AdminInputValidationTest.php`.
- [#42] `DirectoryLayer` no longer double-prepends the content subspace
  key when constructing a returned `DirectorySubspace`. The prefix stored
  in a directory node already includes the content subspace key
  (`createInternal` composes `contentSubspace->key() . $allocatedPrefix`),
  but `contentsOfNode()`, `createInternal()`, and `removeInternal()`
  prepended it again. For the default (empty) content subspace this was
  harmless; inside a partition it produced a doubled prefix
  (P + P + key instead of P + key), landing directories at the wrong
  location and breaking cross-binding interop. Unit tests in
  `tests/Unit/DirectoryDoublePrefixTest.php` and functional tests in
  `tests/Integration/DirectoryTest.php` cover both the empty and
  non-empty content subspace cases.
- [#47] `NativeClient::ensureNetwork()` previously left the client in a wedged,
  inconsistent state when initialization failed part-way through: if
  `fdb_setup_network()` succeeded but a later step (`dlopen`, `dlsym`,
  `pthread_create`) threw, `networkStarted` stayed `false` even though the
  network thread loop was already set up. A retry then called
  `fdb_setup_network()` a second time (error 2200: network already set up),
  no shutdown handler was registered and `fdb_stop_network()` was never
  called, so the process could not be shut down cleanly. The fact that
  `fdb_setup_network()` has succeeded is now tracked separately
  (`isNetworkSetup()`) and any failure after setup triggers a consistent
  rollback — `fdb_stop_network()` (the documented cleanup when the network
  thread cannot be created), releasing the `dlopen`'d library handle and
  clearing both flags — so the client is left in a clean "not started" state
  that can be retried safely and whose shutdown path cannot wedge. As part of
  this the `dlerror()` message is now NULL-checked before `FFI::string()`
  (dlerror returns NULL when no error occurred, which previously caused a
  `TypeError` instead of the intended exception). Coverage:
  `tests/Unit/NativeClientPartialInitTest.php` (5 cases against a compiled
  stub library, failure injection at setup / dlopen / dlsym / pthread_create,
  no live cluster needed) and
  `tests/Integration/NetworkLifecycleTest::networkCanBeStoppedAndRestarted`
  (full stop → re-setup → restart round trip against a live cluster).
- [#38] `Transaction::snapshot()` no longer caches the `Snapshot` on its
  parent `Transaction`. The cached instance held a strong back-reference to
  the transaction, forming a reference cycle
  (`Transaction -> snapshotInstance -> Snapshot -> parentTransaction`) whose
  refcount never reached zero on scope exit. As a result
  `fdb_transaction_destroy()` did not run deterministically — it was deferred
  to the PHP cycle collector, and with `zend.enable_gc=0` until process
  shutdown, so long-running workers (FPM/RoadRunner/Swoole/queue consumers)
  accumulated undestroyed native transaction handles: the cycle was created on
  every `Database::readTransact()`, every directory create/open (through
  `HighContentionAllocator`) and every `Locality` call. `snapshot()` now
  returns a fresh `Snapshot` each call; read-only semantics are unchanged and
  snapshots still share the parent's native handle (reads remain consistent),
  but the transaction is released deterministically when it goes out of scope.
  Coverage: `tests/Unit/TransactionSnapshotLifecycleTest.php` proves the
  destructor runs at scope exit with the cycle collector out of the picture
  (stubbed native library, no live cluster);
  `tests/Integration/TransactionSnapshotLifecycleTest.php` exercises
  `readTransact()` loops against a live cluster.

### Changed
- [#43] `AdminClient::configure()` and `AdminClient::forceRecovery()` are
  deprecated and now throw `\LogicException` synchronously (after input
  validation) instead of writing to special keys that do not exist in the
  FoundationDB special-key space. Verified against a live cluster: a write to
  `\xff\xff/configuration/redundancy` (or `/storage`) and to
  `\xff\xff/management/force_recovery` fails at commit with
  `special_keys_no_module_found` — the documented `\xff\xff/configuration/`
  module only covers process class types and coordinators, and forced
  recovery is an RPC to the cluster controller (`fdbcli`
  `force_recovery_with_data_loss`), not a special key. Both methods keep
  validating their arguments first, so a malformed string still fails with a
  precise `\InvalidArgumentException`. Use the `fdbcli` `configure` and
  `force_recovery_with_data_loss` commands instead. `docs/admin.md` updated.
- [#54] Maintainability refactor (`src/Directory/HighContentionAllocator.php`,
  `src/Directory/DirectoryLayer.php`). `DirectoryLayer` now uses the imported
  `CrazyGoat\FoundationDB\Subspace` class (via `use`) instead of repeating the
  inline fully-qualified class name in 13 `instanceof` checks. The high-contention
  allocator's `allocate()` was decomposed into well-named private steps
  (`counterStart()`, `advanceWindow()`, `counterAdvancedAway()`) so the window
  retirement predicate and the "read latest counter" re-check have a single,
  documented home instead of inline blocks; the magic transaction-option number
  `30` is replaced by the existing named `TransactionOptions::setNextWriteNoWriteConflictRange()`
  helper. No behaviour change — tuple/key encoding and the window-advance rules
  are byte-for-byte identical.
- [#46] `FoundationDB::open()` / `FoundationDB::openWithConnectionString()`
  previously cached every distinct `Database` for the entire process
  lifetime in an unbounded static array, so an application opening many
  cluster files or connection strings held a growing number of live native
  `FDBDatabase` handles with no eviction except an explicit `close()`.
  The cache is now **bounded**: by default up to `8` distinct databases are
  kept, and opening more evicts the least-recently-used entry. Eviction
  only drops the cache reference — a `Database` still held by the
  application keeps working, and its native handle is released when the
  last reference disappears (its destructor) or on `close()`. The bound is
  configurable via `FoundationDB::setMaxDatabases(int)` /
  `FoundationDB::getMaxDatabases()` (must be `>= 1`; a rejected value
  leaves the current bound untouched) and is reset to `8` by
  `FoundationDB::reset()`. Re-opening same connection still returns the
  cached instance; `close()` still removes a database from the cache.
  Coverage: `tests/Unit/FoundationDBDatabaseCacheTest.php` exercises the
  LRU eviction, capacity bound, configuration validation and reset
  behaviour (pure cache logic via reflection, no live cluster needed);
  `docs/advanced.md` documents cache lifetime, ownership and the new knob.

### Fixed
- [#52] `Database::transact()`, `Database::readTransact()`, and the four
  `watch*` helpers (`watch`, `getAndWatch`, `setAndWatch`,
  `clearAndWatch`) were unbounded `while (true)` loops that relied
  entirely on `fdb_transaction_on_error()` to eventually surface a
  non-retryable error. A persistently conflicting workload could
  therefore spin indefinitely under the default. The fix introduces
  an opt-in, process-wide ceiling enforced by a bounded retry loop,
  `Database::runWithRetry()`, that throws a new
  `CrazyGoat\FoundationDB\TransactionRetryLimitExceededException`
  when the configured ceiling is hit:

  | Knob                                            | Default | On violation                                          |
  |-------------------------------------------------|---------|-------------------------------------------------------|
  | `FoundationDB::defaultTransactionRetryLimit(int)`  | `0` (unbounded) | `\InvalidArgumentException` for `< 0`, otherwise the loop throws `TransactionRetryLimitExceededException` after N retries. |
  | `FoundationDB::defaultTransactionTimeoutSeconds(float)` | `0.0` (unbounded) | `\InvalidArgumentException` for `< 0.0`, otherwise the loop throws when wall-clock budget is exhausted. |

  Both ceilings default to `0` ("unbounded"), preserving the
  historical `while (true)` semantics for users who do not opt in.
  Setting either or both to a positive value bounds the loop
  deterministically. The exception carries the actual attempt count
  and elapsed wall-clock seconds, so the application knows whether
  it tripped on the attempt-count or the wall-clock ceiling and can
  surface that to operators (the exception message distinguishes
  the two). The pure predicate `Database::checkRetryLimit()` is
  exposed so the bounded-retry decision can be exercised in unit
  tests without FFI. The class-level doc-block on
  `TransactionRetryLimitExceededException` documents the new
  contract; `docs/transactions.md` adds a "Bounded retry"
  section explaining the configuration surface and how it differs
  from FDB's own per-transaction `MAX_RETRY_DELAY` / `RETRY_LIMIT`
  options; the unit-test coverage is in
  `tests/Unit/TransactionRetryLimitTest.php` (28 cases covering the
  predicate, configuration validation, exception fields, default
  message pluralization, etc.); the wired-up behaviour against a
  live FDB cluster is covered by
  `tests/Integration/TransactionRetryLimitTest.php` (6 cases
  covering `transact`, `readTransact`, `watch`, default-unbounded,
  wall-clock timeout, and `FoundationDB::reset()` clearing).
- [#73] Reverse range iteration (`getRange` / `getRangeAll` with `reverse: true`)
  now has regression coverage guaranteeing every key is yielded exactly once.
  No change to pagination behavior was required: the reverse branch already
  advances the end selector with `KeySelector::firstGreaterOrEqual($lastKey)`,
  which correctly excludes the already-yielded boundary key. A proposed
  `firstGreaterThan($lastKey)` change was verified against a live cluster to
  cause an infinite loop (the boundary key is returned forever), so it was
  deliberately not applied. Unit coverage lives in `tests/Unit/RangeResultTest.php`
  and end-to-end coverage in `tests/Integration/ReversePaginationTest.php`
  (1000 keys iterated across server batches in both directions).
- [#41] `DirectoryLayer::create()` now validates a caller-supplied
  `prefix` argument before writing anything. Three explicit checks were
  added (and unit + integration tests cover all of them):

  | Condition tested on the proposed prefix                      | Behaviour                                                         |
  |--------------------------------------------------------------|-------------------------------------------------------------------|
  | prefix is `''` (empty)                                       | `DirectoryException`: must not be empty.                          |
  | node-metadata range under the proposed prefix is not empty   | `DirectoryException`: conflicts with existing directory metadata. |
  | content-key range under the proposed prefix is not empty     | `DirectoryException`: overlaps existing content keys.             |
  | none of the above                                            | accepted; directory created                                       |

  Previously, `create(..., $prefix)` only ran the conflict check inside
  the `if ($prefix === null)` allocation branch; a caller-supplied
  prefix was written directly into the subdirs index without any check,
  so a manual prefix overlapping existing metadata or content keys
  silently corrupted or overwrote data. The fix routes caller-supplied
  prefixes through `DirectoryLayer::validateRawPrefix()` (a static,
  self-contained validation helper), which throws with a
  `DirectoryException` carrying a printable rendering of the offending
  key. The check runs inside the transaction before any `set()` call,
  so a failed create leaves no partial state. Strict boundaries
  (empty prefix check, both free-range probes, printable diagnostic
  message) are covered by `tests/Unit/DirectoryPrefixValidationTest.php`;
  end-to-end acceptance and round-trip behavior are covered in
  `tests/Integration/DirectoryTest.php`.
- [#40] `DirectoryLayer::move()` now enforces explicit bounds on its path
  arguments at the PHP trust boundary, replacing the previous silent-
  permissive behavior that allowed moving a directory into its own subtree
  or across a partition boundary. Five explicit checks were added (and unit
  + integration tests cover all of them):

  | Rule tested on the supplied paths                                                                                          | Behaviour                                                                                                |
  |---------------------------------------------------------------------------------------------------------------------------|----------------------------------------------------------------------------------------------------------|
  | `newPath` is empty                                                                                                        | `DirectoryException`: `Path must not be empty.` (existing path guard retained)                           |
  | `oldPath` is empty                                                                                                        | `DirectoryException`: `Path must not be empty.` (existing path guard retained)                           |
  | `newPath` equals `oldPath`                                                                                                | `DirectoryException`: source and destination paths are identical (avoids a no-op that still rewrites the subdirs index) |
  | `newPath` begins with `oldPath` as a prefix (`array_slice($newPath, 0, count($oldPath)) === $oldPath`)                   | `DirectoryException`: destination is inside the source's subtree (would create a cycle / unreachable sub-tree) |
  | `count($oldPath) > 64` or `count($newPath) > 64` (`MAX_MOVE_PATH_DEPTH`)                                                  | `DirectoryException`: path exceeds maximum depth (bounds defence against malformed inputs producing arbitrarily deep entries) |
  | the immediate parents of `oldPath` and `newPath` carry different partition layers                                                              | `DirectoryException`: `partition crossings are disallowed` (a directory must not be silently re-parented out of or into a different partition; the check is on the parents, not on `oldPath`'s own `layer` attribute, because a child borrows its parent's partition membership regardless of its own layer string) |

  Previously, `move(['a'], ['a','b'])` succeeded silently and produced a
  cycle in the subdirs index; `move(['p','a'], ['x','a'])` silently
  re-parented a partition node under a top-level parent, leaving the
  moved prefix in a different layer's content space. The fix routes
  every call through `DirectoryLayer::validateMoveBounds()` (path-only
  checks) and `DirectoryLayer::assertSamePartitionLayer()`
  (layer-aware check), both of which throw `DirectoryException` with a
  printable rendering of the offending paths (control bytes, DEL, high
  bytes, and `/` inside segments are all escaped to `\xHH`) **before any
  `set()` / `clear()` runs**, so a rejected move leaves the directory
  index untouched and the same `oldPath` can be retried with a
  different `newPath`. Path-only validation is covered by 16 cases in
  `tests/Unit/DirectoryMoveBoundsValidationTest.php`; layer-aware
  partition-crossing validation is covered by 8 cases in the same unit
  test; transactional happy and rejection paths (sibling rename,
  re-parenting under an existing parent, same-partition rename, and
  self-subtree rejection leaving the index untouched) are covered in
  `tests/Integration/DirectoryTest.php`. The new contract is
  documented in the class-level doc-block on
  `DirectoryLayer::move()` and in `docs/directory-layer.md`.
- [#48] FoundationDB key/value lengths now checked at the PHP trust boundary
  with explicit, named exceptions instead of an unchecked `strlen()` flowing
  straight into a C `int` FFI parameter. New `KeyValueLimits::assertValidKey()` /
  `assertValidValue()` / `assertValidRangeEndpoint()` / `assertValidFfiLength()`
  enforce:
  - keys may not be empty and may not exceed 10,000 bytes (FDB limit, code 2102);
  - values may not exceed 100,000 bytes (FDB limit, code 2103);
  - any byte string crossing the FFI surface may not exceed 2,147,483,647 bytes
    (the signed 32-bit boundary of libfdb_c's length parameters; the previous
    code would have silently truncated a `> 2 GB` payload before libfdb_c could
    see it).
  Violations throw `\InvalidArgumentException` immediately at the call site
  (`set()`, `clear()`, `clearRange()`, `atomicOp()`, `watch()`, `get()`,
  `getRange()`, `getKey()`, `addReadConflictRange()`, `addWriteConflictRange()`,
  `setOption()`) so the application sees the failure with the offending length
  rather than as an opaque code on `commit()`. The PHP-side guard does not
  change the transaction-size aggregation limit, which `libfdb_c` continues
  to enforce on commit (code 2101).
- [#37] AdminClient::listTenants: end-key for tenant range scan now uses
  `KeyUtil::strinc(self::TENANT_MAP_PREFIX)` instead of a single-quoted `'\xff'` literal.
  The old code silently returned an incomplete tenant list because single-quoted `'\xff'`
  is the 4-byte ASCII string `\xff` (0x5C 0x78 0x66 0x66), not the byte 0xFF. This caused
  all tenants with names starting at or above byte 0x5C (i.e. essentially all lowercase
  letters) to be omitted from the result.
- [#56] PHPStan: configure `--memory-limit=512M` in the `phpstan` composer script to prevent
  analysis from crashing under the default 128M limit on large codebases.
- [#36] FutureStringArray: `await()` now copies `char*` elements into owned PHP strings via
  `FFI::string()` before releasing the future's memory. Previously, the method returned raw
  `FFI\CData` pointers that became dangling after `releaseMemory()`, causing use-after-free in
  `getAddressesForKey()` and any other consumer.
- [#51] RangeResult: `limit: 0` now correctly returns an empty result instead of one full batch.
  Previously, passing `limit: 0` to `RangeOptions` was equivalent to "unlimited" for the first
  batch and then stopped immediately, producing an ambiguous single-batch result. `limit: 0` is
  now explicitly treated as "no rows" (empty iterator), while `limit: null` remains the way to
  request all matching rows.
- [#50] `ReadTransaction::getInt()` and `HighContentionAllocator::decodeCount()` now reject
  stored values longer than 8 bytes with a clear `RuntimeException` instead of silently
  truncating to the first 8 bytes via `unpack('P')`. The previous behavior could return
  a wrong integer value if the stored value was malformed or larger than the 8-byte
  little-endian integer contract.
- [#39] `Tuple::unpack()` and the encode side now reject
  deeply-nested inputs at a fixed, public bound
  (`Tuple::MAX_NESTING_DEPTH`, currently `100`) instead of
  recursing without limit. Previously, a stored value made up
  entirely of `\x05` TYPE_NESTED bytes (the issue's PoC was
  hundreds of kilobytes) would exhaust the call stack and abort
  the process whenever an application called `unpack()` /
  `Subspace::unpack()` on data produced by a less-trusted writer.
  The bound is enforced symmetrically on
  `Tuple::pack()`, `Tuple::unpack()`,
  `Tuple::packWithVersionstamp()`,
  `Tuple::hasIncompleteVersionstamp()`, and on the encode-side
  helpers `findVersionstampOffset` and `countVersionstamps`. Any
  payload whose deepest recursion step would exceed
  `MAX_NESTING_DEPTH` raises
  `\InvalidArgumentException` immediately at the offending call;
  wire bytes that round-trip just at the limit are still accepted,
  so legitimate deeply-nested user data is unaffected.

### Added
- [#45] `tests/Integration/DirectoryTest::directoryPartitionSubdirectories`
  previously only asserted that a child directory created inside a partition
  had the right path and *existed* — it never wrote or read an actual key
  through the returned subspace, so a non-interoperable partition prefix
  layout could pass CI. The test now asserts the child subspace's prefix
  lives strictly inside the partition's prefix space, round-trips a write
  through `$sub->pack(['k'])` and reads it back via a raw
  `getRangeAllStartsWith($partition->rawPrefix)` scan, proving partition-born
  content keys land inside (not outside or colliding with) the partition
  boundary.
- [#71] `Database::getClientStatus()` now accepts an optional `bool $asArray = false`
  parameter. When `true`, it returns the decoded status as an
  `array<string, mixed>`, making its return type consistent with
  `AdminClient::getClusterStatus()`. The default (`false`) preserves the
  previous raw-JSON-string return type, so the change is fully
  backward-compatible. `tests/Integration/DatabaseMonitoringTest.php` adds a
  test asserting the parsed array form, and `tests/Integration/RebootWorkerTest.php`
  now consumes the array form directly instead of manually decoding JSON.
