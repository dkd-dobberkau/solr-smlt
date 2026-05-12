# Solr 10 Port — Design

**Date:** 2026-05-12
**Status:** Approved, ready for implementation plan
**Scope:** Add Solr 10 support to the SMLT plugin while preserving Solr 9.10.1.

## Goal

Ship the `solr-semantic-mlt` plugin against both Apache Solr 9.10.1 and Apache Solr 10.0.0 from a single `main` branch, producing two distributable JARs from one Maven build with profile selection.

## Non-goals

- Adding an integration-test stage to CI that runs `test-smlt.sh` against a live Solr.
- Bumping the demo embedding-vector dimension from 8 to a production size (384/768/1024/1536).
- Updating EXT:solr (the upstream TYPO3 Solr extension) compatibility metadata.
- Tracking Solr 10.1.x or later — we pin to 10.0.0; a follow-up bumps it.

## Architecture overview

- **One Maven POM, two profiles** — `-Psolr9` (default, current behavior) and `-Psolr10`. Each profile sets `solr.version`, the Java `release` target, the artifact classifier, and the version-specific source directory.
- **Two source trees** — `src/main/java-solr9/` and `src/main/java-solr10/`, each containing a complete `SemanticMoreLikeThisComponent.java`. No `src/main/java/` shared tree.
- **Two docker-compose files** — `docker-compose.yml` (Solr 10, new default) + `docker-compose.solr9.yml` (preserves the current Solr 9 demo).
- **CI matrix** — every push and PR runs `{solr9 + Java 17, solr10 + Java 21}` in parallel, both required.
- **TYPO3 extension** — unchanged code; README compatibility note only. The HTTP API contract is unchanged.

## Maven build

### Changes to `pom.xml`

- Remove the top-level `<solr.version>9.10.1</solr.version>` property; move it into each profile.
- Drop the explicit `<source>` / `<target>` in `maven-compiler-plugin`; use `<release>${java.release}</release>` driven by profile properties.
- Add `build-helper-maven-plugin` 3.6.0 with the `add-source` goal in the `generate-sources` phase, pointing at `${solr.source.dir}`.
- Add `maven-jar-plugin` 3.4.1 with `<classifier>${solr.classifier}</classifier>` so the artifact name encodes the target Solr line.

### Profiles

```xml
<profile>
  <id>solr9</id>
  <activation><activeByDefault>true</activeByDefault></activation>
  <properties>
    <solr.version>9.10.1</solr.version>
    <java.release>17</java.release>
    <solr.classifier>solr9</solr.classifier>
    <solr.source.dir>src/main/java-solr9</solr.source.dir>
  </properties>
</profile>
<profile>
  <id>solr10</id>
  <properties>
    <solr.version>10.0.0</solr.version>
    <java.release>21</java.release>
    <solr.classifier>solr10</solr.classifier>
    <solr.source.dir>src/main/java-solr10</solr.source.dir>
  </properties>
</profile>
```

### Build invocations

- `mvn clean package` → Solr 9 JAR (default profile active).
- `mvn clean package -Psolr10` → Solr 10 JAR.
- The two profiles are mutually exclusive; CI runs them as separate jobs.

### Artifact paths

- `target/solr-semantic-mlt-1.0.0-SNAPSHOT-solr9.jar`
- `target/solr-semantic-mlt-1.0.0-SNAPSHOT-solr10.jar`

## Source trees

### Layout

```
src/main/
├── java-solr9/
│   └── org/apache/solr/handler/component/
│       └── SemanticMoreLikeThisComponent.java   (moved verbatim from current src/main/java/)
└── java-solr10/
    └── org/apache/solr/handler/component/
        └── SemanticMoreLikeThisComponent.java   (ported)
```

The current `src/main/java/` directory is removed after its contents move to `src/main/java-solr9/`.

### Solr 9 source

Byte-for-byte identical to the current `src/main/java/org/apache/solr/handler/component/SemanticMoreLikeThisComponent.java`. Move only.

### Solr 10 source — anticipated diffs

1. **`FloatVectorValues` iteration.** Lucene 10 removed `DocIdSetIterator` inheritance from `FloatVectorValues`. Today's `readVector` uses `vectorValues.advance(localDocId)` + `vectorValues.vectorValue()`. The Solr 10 path obtains the iterator via `vectorValues.iterator()`, advances that, then calls `vectorValues.vectorValue(ord)` indexed by the returned ordinal.
2. **`TopDocs.totalHits.value`.** Public field became a method in Lucene 10. Change to `.value()`.
3. **`MoreLikeThis`.** Class likely moved out of `org.apache.lucene.queries.mlt`. The Solr 10 source updates the import; if the class has been removed entirely from Solr 10, the port reimplements the MLT term-extraction loop using `TermVectors` + a top-N term frequency selection feeding a `BooleanQuery` (~40-60 LOC). This verification is the first step of the implementation plan and may expand its scope.
4. **`storedFields().document(...)`.** Same API in Lucene 10. No change expected.
5. **`KnnFloatVectorQuery`.** Present in Lucene 10. No change expected.

## Docker / runtime

### `docker-compose.yml` (Solr 10, new default)

- `builder`: image `maven:3.9-eclipse-temurin-21`. Command `mvn clean package -Psolr10 -DskipTests -q`. Healthcheck looks for `target/solr-semantic-mlt-1.0.0-SNAPSHOT-solr10.jar`.
- `solr`: image `solr:10.0.0`. Volume mounts unchanged (`./target` → `/opt/solr/plugins`, configset mount unchanged). Startup command (`solr start -f`, `solr create_core`) unchanged.
- `dataloader`: unchanged.

### `docker-compose.solr9.yml` (preserves current behavior)

Identical to today's `docker-compose.yml`, with two changes:

- Builder command becomes explicit: `mvn clean package -Psolr9 -DskipTests -q`.
- Healthcheck artifact filename includes the `-solr9` classifier.

Solr image stays `solr:9.10.1`.

### Plugin mounting rule

Both compose files mount `./target` into Solr's plugin directory. Switching demos must start from a clean `target/`: the README documents `docker compose down -v` before switching. The builder service's `mvn clean package` re-creates `target/` containing only the matching classifier JAR.

### README commands

- `docker compose up --build` → Solr 10 demo.
- `docker compose -f docker-compose.solr9.yml up --build` → Solr 9 demo.
- Solr UI exposed on `:8983` in both.

## CI

### `.github/workflows/ci.yml`

Matrix strategy:

```yaml
strategy:
  fail-fast: false
  matrix:
    include:
      - solr: solr9
        java: '17'
      - solr: solr10
        java: '21'
```

Per-job steps:

1. `actions/checkout@v4`.
2. `actions/setup-java@v4` with `distribution: temurin`, `java-version: ${{ matrix.java }}`, Maven cache enabled.
3. `mvn -B clean package -P${{ matrix.solr }}`.
4. Upload the resulting JAR as a build artifact named `solr-semantic-mlt-${{ matrix.solr }}`.

No integration tests in CI; `test-smlt.sh` remains a developer-run smoke test.

Branch protection: both matrix jobs become required checks. The user updates GitHub branch-protection settings after the first matrix run so the new job names are selectable.

### `.github/workflows/release.yml`

Update the release workflow so each release attaches both classifier JARs to the GitHub release:

- Build both: `mvn package -Psolr9` (Java 17) and `mvn package -Psolr10` (Java 21), as two jobs or two sequential steps with `setup-java` re-runs.
- Attach `solr-semantic-mlt-<tag>-solr9.jar` and `solr-semantic-mlt-<tag>-solr10.jar` to the GitHub release.
- Release notes template adds a "Compatibility" section mapping each JAR to its Solr line.

## TYPO3 extension

No code changes. The extension is an HTTP client of the SMLT request handler; the API contract (parameters `smlt.id`, `smlt.count`, `smlt.mode`, `smlt.vectorWeight`, `smlt.mltWeight`, `debugQuery`; response under the `semanticMoreLikeThis` key) is identical between the Solr 9 and Solr 10 builds.

Only touch:

- `typo3-extension/README.md`: add a "Compatible with" line covering both Solr 9.10.1 and Solr 10.0.0 and noting which plugin JAR to deploy with each.

No `composer.json` bump, no TYPO3 version constraint changes.

## Top-level docs

- `README.md`: update Build & Run with both compose commands; add a "Choosing your Solr version" subsection covering the classifier JARs and the compose files.
- `CLAUDE.md`: update Project Overview from "Apache Solr 9.10.1 search component plugin" to "Apache Solr 9.10.1 and 10.0.0 search component plugin"; update Build & Run and Key Files to mention both profiles and both compose files.
- `test-smlt.sh`: unchanged.

## Open question (resolved during implementation, not now)

Whether Lucene 10 / Solr 10 has removed `org.apache.lucene.queries.mlt.MoreLikeThis` outright. The implementation plan's first step verifies this against the real Solr 10 JARs and adjusts the Solr 10 source-tree scope accordingly. If the class is gone, the Solr 10 source reimplements MLT term extraction inline (~40-60 LOC); if it has only moved, the port is an import fix.

## Implementation order (to be detailed in the plan)

1. Verify Solr 10 API surface against real JARs (resolves the open question above).
2. Move current `src/main/java/` to `src/main/java-solr9/`; confirm `mvn package` still produces the same Solr 9 JAR (now with classifier).
3. Update `pom.xml` with profiles, build-helper, jar-plugin classifier.
4. Write `src/main/java-solr10/.../SemanticMoreLikeThisComponent.java`.
5. Add `docker-compose.solr9.yml`; update `docker-compose.yml` to Solr 10.
6. Update GitHub Actions CI + release workflows.
7. Update READMEs and `CLAUDE.md`.
8. Run `test-smlt.sh` against both demos manually to confirm the HTTP contract holds.
