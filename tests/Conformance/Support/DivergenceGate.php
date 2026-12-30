<?php

declare(strict_types=1);

namespace Qiick\Standards\Conformance\Support;

/**
 * Reads and validates `qiick-standards.json` conformance divergences.
 *
 * A product may skip a check only with:
 * `{ "C12": { "reason": "...", "decision": "knowledge/decisions/...", "review_by": "YYYY-MM-DD" } }`
 *
 * An optional `"engines": ["mysql"]` limits the exception to the engines that need it
 * (`mysql` covers MariaDB); the check runs as usual on the others. A present `engines`
 * must be a non-empty list: `null` is refused rather than read as "every engine".
 * Declarations scoped to another engine are still validated (unknown id, expiry) on
 * every engine, so each CI leg catches them.
 *
 * Registry-item divergences stay string reasons, and other checks read objects such as
 * `fortify-registration` (lowercase ASCII kebab-case), which are ignored here.
 * Any other object key must be exactly `C<digits>` (ASCII, no whitespace): `C-999`, `c12`, ` C11`
 * and look-alikes such as `Cſ11` are refused, not ignored,
 * and `engines` must be a JSON list (`{"0": "mysql"}` is refused).
 */
final class DivergenceGate
{
    /**
     * @param array<string, array{reason: string, decision: string, review_by: string}> $divergences
     * @param list<string> $knownCheckIds
     * @param list<string> $otherEngineCheckIds Declared ids scoped to engines other than the current one
     */
    public function __construct(
        private readonly array $divergences,
        private readonly array $knownCheckIds,
        private readonly \DateTimeImmutable $today,
        private readonly array $otherEngineCheckIds = [],
    ) {}

    /**
     * @param list<string> $knownCheckIds
     */
    public static function fromBasePath(string $basePath, array $knownCheckIds, ?\DateTimeImmutable $today = null, ?string $driver = null): self
    {
        $path = $basePath.'/qiick-standards.json';
        $divergences = [];
        $otherEngineCheckIds = [];

        if (is_file($path)) {
            $json = (string) file_get_contents($path);
            /** @var array{divergences?: array<string, mixed>} $decoded */
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            // Objects stay objects here, so a JSON object such as {"0": "mysql"} cannot pass for a list.
            $rawDivergences = json_decode($json, false, 512, JSON_THROW_ON_ERROR)->divergences ?? null;

            foreach ($decoded['divergences'] ?? [] as $key => $value) {
                // Other checks key their objects in ASCII kebab-case (`fortify-registration`); anything else must be a check id.
                if (! is_array($value) || preg_match('/^(?!c(?![a-z]))[a-z][a-z0-9-]*\z/', (string) $key) === 1) {
                    continue;
                }

                if (preg_match('/^C\d+\z/', (string) $key) !== 1) {
                    throw new \RuntimeException("Divergence \"{$key}\" is not a valid conformance check id (C followed by digits).");
                }

                $reason = $value['reason'] ?? null;
                $decision = $value['decision'] ?? null;
                $reviewBy = $value['review_by'] ?? null;

                if (! is_string($reason) || trim($reason) === '') {
                    throw new \RuntimeException("Divergence \"{$key}\" needs a non-empty reason.");
                }

                if (! is_string($decision) || trim($decision) === '') {
                    throw new \RuntimeException("Divergence \"{$key}\" needs a decision path.");
                }

                if (! is_string($reviewBy) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $reviewBy)) {
                    throw new \RuntimeException("Divergence \"{$key}\" needs review_by as YYYY-MM-DD.");
                }

                $hasEngines = array_key_exists('engines', $value);
                $engines = $value['engines'] ?? null;

                $isEngineListValid = is_array($rawDivergences->{$key}->engines ?? null) && is_array($engines) && $engines !== []
                    && array_filter($engines, fn (mixed $engine): bool => ! in_array($engine, ['mysql', 'pgsql'], true)) === [];

                if ($hasEngines && ! $isEngineListValid) {
                    throw new \RuntimeException("Divergence \"{$key}\" engines must list mysql, pgsql or both.");
                }

                if (is_array($engines) && $driver !== null && ! in_array($driver === 'mariadb' ? 'mysql' : $driver, $engines, true)) {
                    $otherEngineCheckIds[] = (string) $key;
                }

                $divergences[$key] = [
                    'reason' => $reason,
                    'decision' => $decision,
                    'review_by' => $reviewBy,
                ];
            }
        }

        return new self($divergences, $knownCheckIds, $today ?? new \DateTimeImmutable('today'), $otherEngineCheckIds);
    }

    /**
     * @return array{reason: string, decision: string, review_by: string}|null
     */
    public function for(string $checkId): ?array
    {
        return $this->isDiverged($checkId) ? $this->divergences[$checkId] : null;
    }

    public function isDiverged(string $checkId): bool
    {
        return isset($this->divergences[$checkId]) && ! in_array($checkId, $this->otherEngineCheckIds, true);
    }

    /**
     * Validate unknown ids and expired review_by dates of every declaration, other engines included.
     *
     * @throws \RuntimeException
     */
    public function assertDeclarationsAreValid(): void
    {
        $known = array_flip($this->knownCheckIds);

        foreach ($this->divergences as $checkId => $divergence) {
            if (! isset($known[$checkId])) {
                throw new \RuntimeException(
                    "Unknown conformance check id \"{$checkId}\" in divergences.",
                );
            }

            $reviewBy = \DateTimeImmutable::createFromFormat('Y-m-d', $divergence['review_by']);

            if ($reviewBy === false) {
                throw new \RuntimeException("Divergence \"{$checkId}\" has an invalid review_by.");
            }

            if ($reviewBy < $this->today) {
                throw new \RuntimeException(
                    "Divergence \"{$checkId}\" review_by {$divergence['review_by']} has expired; re-review or remove it.",
                );
            }
        }
    }

    /**
     * @param list<string> $passingCheckIds Check ids that ran green without needing a skip
     *
     * @throws \RuntimeException
     */
    public function assertNoStaleDeclarations(array $passingCheckIds): void
    {
        $passing = array_flip($passingCheckIds);

        foreach ($this->declaredCheckIds() as $checkId) {
            if (isset($passing[$checkId])) {
                throw new \RuntimeException(
                    "Divergence \"{$checkId}\" is stale: the check passes. Remove it from qiick-standards.json.",
                );
            }
        }
    }

    /**
     * Ids whose exception applies on the current engine.
     *
     * @return list<string>
     */
    public function declaredCheckIds(): array
    {
        return array_values(array_diff(array_keys($this->divergences), $this->otherEngineCheckIds));
    }
}
