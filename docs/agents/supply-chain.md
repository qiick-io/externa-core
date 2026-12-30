> **Managed file.** Generated from qiick-io/app-ui standards. Do not edit in product repos; change `standards/` in app-ui and run the sync from your pinned app-ui ref.

# Supply chain and release artefacts

- **F23 Signed release tags:** the maintainer creates release tags locally with `git tag -s`; the release workflow runs `signed-tag / verified`, which fails unless GitHub shows the tag as Verified, and every publishing job needs it.
- **F24 Supply chain:** lock files committed in products; `composer audit` and `npm audit --omit=dev --audit-level=high` on every PR and every night; Dependabot for Composer, npm and GitHub Actions; every accepted advisory written down with a reason and a date; release artefacts (Docker images, archives) carry a build provenance attestation.
- **F32 Code scanning:** public `qiick-io` repositories run CodeQL and OpenSSF Scorecard weekly and on pushes to `develop`. They use standard hosted runners, display a Scorecard badge and report to GitHub code scanning. PHP uses PHPStan at max and the existing checks.
- **F33 Release inventory:** every GitHub release attaches a CycloneDX SBOM. Release artefacts that already carry build provenance also carry an SBOM attestation.
- **F54 VEX next to the SBOM:** a release whose SBOM lists a component with a known advisory that does not affect the product publishes an [OpenVEX](https://github.com/openvex/spec/blob/main/OPENVEX-SPEC.md) v0.2.0 document with a reviewed statement, attested on the same source archive as the SBOM. CSAF only on a downstream request. Pilot: excubia-app.
- **F36 Build provenance (SLSA):** every repo's GitHub release calls `release-sbom.yml` from a job on `release: published` that grants `contents`, `id-token` and `attestations: write`; the workflow builds the SBOMs and a source archive from the signed tag in a read-only job, attests them in a job that only signs, publishes them in a job that only writes assets, and verifies the published copies with `gh attestation verify`.

Which of these rules CI checks, and from when, is in the [data and operations rules](operations.md#where-each-rule-is).

## F23 Signed release tags

**Rule.** The maintainer creates every release tag on their own machine, signed: `git tag -s vX.Y.Z -m vX.Y.Z <merge commit>` with a GPG or SSH key registered on GitHub as a signing key (`git config tag.gpgSign true` makes every annotated tag signed), then pushes it. A tag created in the GitHub UI, by `gh release create` on a missing tag, or by an agent is not signed and fails. Every repo that tags releases has a workflow on `push: tags: ['v*']` that calls the reusable `signed-tag.yml` with the job id `signed-tag`; the check `signed-tag / verified` fails unless the tag is an annotated tag that GitHub shows as **Verified**. Every job that publishes from the tag (GitHub Release, Docker image, package) `needs: signed-tag`.

```yaml
on:
    push:
        tags: ['v*']

jobs:
    signed-tag:
        uses: qiick-io/app-ui/.github/workflows/signed-tag.yml@<sha> # vX.Y.Z
    docker-image:
        needs: signed-tag
        # …
```

**Why.** On 2026-11-25 every release tag of the fleet was a lightweight tag: it carries no signature, so nothing proves that the maintainer, and not a leaked token or a compromised account, chose that commit for the release. The `release tags: immutable` ruleset stops a tag from moving after it is pushed; the signature proves who pushed it. Composer and Packagist install by tag, so the tag is the release.

**Checked by.** `signed-tag / verified` on every tag push (the reusable workflow reads `gh api repos/<repo>/git/tags/<sha>` and its `verification`). F23 in the conventions check: the repo's workflows call `signed-tag.yml`.

**Exceptions.** Tags pushed before 2026-11-25 stay as they are (immutable); the rule starts with the next release of each repo.

## F24 Supply chain

**Rule.**

- **Lock files:** a product commits `composer.lock` and its npm lock file and installs from them in CI (`composer install`, `npm ci`). A package commits neither, because the product's lock decides; its CI tests both ends (`lowest` and `stable`, the package matrix).
- **Audits:** every PHP repo runs `composer audit` and every repo with a `package.json` runs `npm audit --omit=dev --audit-level=high` on every pull request and on the nightly run, failing on an advisory. An advisory that does not apply (the vulnerable function is never called, no fix exists yet) is accepted in `composer.json` `config.audit.ignore` with its reason, or for npm in `docs/dependencies.md`, with the date to look again; an acceptance without a reason is a finding.
- **An advisory in a dependency:** raise its minimum version in `composer.json` or `package.json` on `develop` at once, together with the lowest version the package matrix tests, and ship it with the next release. `main` holds releases only, so it gets the fix with the release PR.
- **Dependabot:** `.github/dependabot.yml` covers `composer`, `npm` (where there is a `package.json`), `docker` (where the product builds an image) and `github-actions`. Use the fleet's weekly minor and patch groups. The `github-actions` entry ignores `qiick-io/app-ui*` so the standards sync owns the reusable workflow pins. Security updates are on in the repo settings. [Dependabot template](https://github.com/qiick-io/app-ui/blob/develop/standards/templates/dependabot.yml)
- **New dependencies** need the maintainer's OK and a row in the dependency register (the dependency rules); actions are pinned by SHA (F15).
- **Provenance:** a workflow that publishes a Docker image or a release archive attests it with `actions/attest-build-provenance`, so an operator can check with `gh attestation verify` that the artefact was built by the repo's workflow from the signed tag (F23).

**Why.** On 2026-11-25 `composer audit` ran in six of the eight packages and in one product (externa-core); `npm audit` only in externa-core, although every product ships a frontend; Dependabot was configured in eight of the nineteen repos; no workflow attested what it built. The products are what operators install, so the products are where an unaudited dependency reaches a server.

**Checked by.** F24 in the conventions check: a PHP repo's workflows run `composer audit`, a repo with `package.json` runs `npm audit` (or `pnpm audit`), `.github/dependabot.yml` lists `github-actions` and the repo's package ecosystems, a product has `composer.lock`, and a workflow that pushes an image (`docker/build-push-action` with `push: true`) also runs `attest-build-provenance`.

**Exceptions.** A repo without a release artefact (packages: Packagist builds from the tag) needs no attestation.

## F32 Code scanning

Call the pinned `codeql.yml` and `scorecard.yml` reusable workflows on pushes to `develop` and weekly. CodeQL analyzes `actions` and `javascript-typescript` where there is JavaScript or TypeScript source. CodeQL [does not support PHP](https://docs.github.com/en/code-security/tutorials/customize-code-scanning/prepare-code-for-analysis). Packages gate on PHPStan at `max` and retain their existing checks. Apps keep their existing PHPStan gate and run a separate advisory `max` pass until they can enforce that level.

Pin every app-ui reusable workflow to a full commit SHA reachable from app-ui's `develop`, `main`, or a published tag. Use that same SHA for any `standards-ref` input. After a squash merge, use the squash commit from the target branch. A pin to the pull request head can stop resolving when GitHub deletes the source branch.

Upload the Scorecard SARIF to GitHub code scanning. OpenSSF Scorecard rejects any push outside the repository's default branch, so `scorecard.yml` skips those runs; the weekly schedule and pushes to the default branch still produce SARIF. Scorecard publishes badge data from the default branch, so include pushes to `main` when it is the default branch. Add the [official Scorecard badge](https://github.com/ossf/scorecard-action#scorecard-badge) to the README. Keep both scans outside the required checks. Use standard GitHub-hosted Ubuntu runners on public `qiick-io` repositories only. Private repositories and the marketing sites are outside F32.

**Checked by.** `fleet-security-check.yml` verifies the public repository's scanner calls, triggers and README badge. The workflow runs show whether GitHub accepted the SARIF and Scorecard published the badge data.

## F33 CycloneDX release inventory

Call `release-sbom.yml` from the GitHub release workflow on `release: published`. It verifies the release tag (F23), checks out the tagged source and attaches `composer.cdx.json` for the Composer project, `npm.cdx.json` for the npm project, or both. Use [cyclonedx/cyclonedx-php-composer](https://github.com/CycloneDX/cyclonedx-php-composer) and [@cyclonedx/cyclonedx-npm](https://github.com/CycloneDX/cyclonedx-node-npm) with pinned versions. Products use the release locks. Libraries without a Composer lock record a release-time production resolution of their manifest.

For an artefact that already has build provenance, also use [`actions/attest-sbom`](https://github.com/actions/attest-sbom) on the same artefact path or digest and the matching CycloneDX JSON. Keep the attestation step next to the provenance step and grant `id-token: write` and `attestations: write` to that job. The maintainer continues to create the tag and publish the GitHub release.

**Checked by.** `fleet-security-check.yml` checks the caller and looks for an SBOM attestation alongside an existing build provenance action. The release job fails if no production inventory can be generated or uploaded.

**Exceptions.** None.

## F54 VEX next to the SBOM

**Rule.** The SBOM (F33) says which components a release contains; a scanner run on it reports every advisory of those components, including ones the product never reaches. A VEX document says, per advisory, whether the release is affected. The fleet format is **OpenVEX v0.2.0** (decision 2026-12-10); a CSAF VEX profile document is produced only when a downstream user asks for one.

- **Source.** The repo keeps the reviewed statements in `security/vex-statements.json`: per statement the advisory (`name` plus `aliases`, the GHSA and the CVE when one exists), the affected component as a Composer or npm package name, the `status`, the machine-readable `justification` label, an `impact_statement` with the evidence a reviewer can check, and `reviewed_on`. Only the maintainer's review adds or changes a statement.
- **Statuses.** `not_affected` needs a justification label from the spec (`component_not_present`, `vulnerable_code_not_present`, `vulnerable_code_not_in_execute_path`, `vulnerable_code_cannot_be_controlled_by_adversary`, `inline_mitigations_already_exist`); `affected` needs an `action_statement`; `under_investigation` and `fixed` need nothing more. An advisory the product is affected by is handled as a security release (F41), not hidden in a VEX.
- **Release document.** At release, the generator writes `<repo>-<tag>.openvex.json`: `@context` `https://openvex.dev/ns/v0.2.0`, `@id` the asset's download URL, `author` the organisation, `timestamp` the tagged commit's time in UTC (so a rerun builds the same bytes), and one product `pkg:github/qiick-io/<repo>@<tag>` whose subcomponent is the package at its version in the release lock. It fails when a statement's package is not in the lock (a stale statement) or a status lacks its required field.
- **Attestation.** The document is attested with `actions/attest` (`predicate-type: https://openvex.dev/ns/v0.2.0`) on the source archive that `release-sbom.yml` published and attested, uploaded next to the SBOMs, and verified with `gh attestation verify --predicate-type https://openvex.dev/ns/v0.2.0`.

**Why.** Approved with the general standards on 2026-12-10: the audit found SBOMs on the releases but no machine-readable statement of which advisories matter, so every consumer re-triaged the same framework advisories by hand.

**Checked by.** The pilot release job in excubia-app (`security-release.yml`, job `release-vex`) and its generator test. Once the pilot has shipped one release, the generator moves into `release-sbom.yml`, behind the presence of `security/vex-statements.json`.

**Exceptions.** A repo with no reviewed statement publishes no VEX.

## F36 Build provenance (SLSA)

**Rule.** Every repo's GitHub release workflow calls the reusable `release-sbom.yml` on `release: published` (F33). The **job that calls it** grants `contents: write`, `id-token: write` and `attestations: write`: a reusable workflow cannot raise its caller's permissions, and a grant on another job does not reach it.

```yaml
on:
    release:
        types: [published]

jobs:
    release-sbom:
        uses: qiick-io/app-ui/.github/workflows/release-sbom.yml@<sha> # vX.Y.Z
        permissions:
            contents: write
            id-token: write
            attestations: write
```

After the signed tag check (F23) the workflow runs three jobs, each with only what it needs:

1. **`inventory`** (`contents: read`, no OIDC token): generates the CycloneDX inventories with the pinned Composer and npm tools and builds `<repo>-<tag>.tar.gz` with `git archive` from the tag. The dependency tooling never sees a write or signing permission.
2. **`attest`** (`id-token: write`, `attestations: write`): signs the files it downloads with [`actions/attest`](https://github.com/actions/attest): [SLSA build provenance](https://slsa.dev/spec/v1.0/provenance) for the archive and every inventory, and one SBOM attestation per inventory bound to the archive.
3. **`publish`** (`contents: write`): uploads each file unless the release already has an asset of that name with the **same SHA-256**; an asset with other bytes fails the job (delete it and rerun). It then downloads every asset back, compares it byte for byte, runs `gh attestation verify` on the downloaded copy with the signer workflow, the tag and its commit, and checks that each inventory is exactly the predicate of an SBOM attestation on the archive. Each inventory gets a serial number derived from repo, tag and file (`actions/attest` requires one, and `--output-reproducible` leaves it out), so a rerun builds the same bytes.

A workflow that publishes something else (a Docker image, F24) attests that artefact the same way in its own job. The signing certificate names the reusable workflow in app-ui, not the calling repo, so every verification passes `--signer-workflow`; with `--repo` alone, `gh` expects the caller to be the signer and rejects a correct attestation. An operator verifies a download with:

```bash
gh attestation verify <repo>-vX.Y.Z.tar.gz --repo qiick-io/<repo> \
    --signer-workflow qiick-io/app-ui/.github/workflows/release-sbom.yml --source-ref refs/tags/vX.Y.Z
gh attestation verify <repo>-vX.Y.Z.tar.gz --repo qiick-io/<repo> \
    --signer-workflow qiick-io/app-ui/.github/workflows/release-sbom.yml --source-ref refs/tags/vX.Y.Z \
    --predicate-type https://cyclonedx.org/bom
```

The `published` event fires after the release is public, so for a few minutes a release has no inventory yet, and a failed run leaves it without one until it is rerun; the run never leaves stale bytes behind. Repos do not use GitHub's immutable releases (which reject assets added after publishing); turning them on means publishing from a draft first, a change to this rule. A release created with a workflow's own `GITHUB_TOKEN` starts no `release` workflow: the maintainer publishes releases with their own account (the release rules).

**Why.** On 2026-11-29 no workflow in the fleet attested anything: `release-sbom.yml` attached inventories that nothing tied to the code, and F24 asked for provenance only where an image is pushed. Packagist installs from the tag, so the archive of the signed tag is what a self-hosted operator runs; provenance proves that this repo's workflow built it from that tag, and the SBOM attestation proves which dependencies the inventory belongs to. `actions/attest` is the upstream action for both modes (`attest-build-provenance` v4 and `attest-sbom` are wrappers over it). The review of the first version split the jobs so that third-party tooling never runs next to a signing token, and made a rerun compare digests instead of names.

**Checked by.** F36 in the conventions check, on the exact caller job: its workflow runs on `release: types: [published]`, and its own `permissions` (or the workflow's, when the job has none) grant the three writes. F24 and `fleet-security-check.yml` (F33) read attestation steps one by one: `actions/attest` with `sbom-path` is an SBOM attestation, without it provenance.

**Exceptions.** A private repository cannot attest on the fleet's GitHub plan (artifact attestations need GitHub Enterprise Cloud there); it diverges F36 with that reason.
