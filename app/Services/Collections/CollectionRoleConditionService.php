<?php

declare(strict_types=1);

namespace App\Services\Collections;

use App\Enums\FieldTypeEnum;

/** Compiles the same unambiguous value comparisons for draft, stored and typed role predicates. */
final class CollectionRoleConditionService
{
    public function valueKind(FieldTypeEnum $type): string
    {
        return match ($type) {
            FieldTypeEnum::Boolean => 'boolean',
            FieldTypeEnum::Number, FieldTypeEnum::Slider => 'number',
            FieldTypeEnum::Image, FieldTypeEnum::Files, FieldTypeEnum::ManyToOne => 'id',
            FieldTypeEnum::Map, FieldTypeEnum::OneToMany, FieldTypeEnum::ManyToMany, FieldTypeEnum::M2a, FieldTypeEnum::Blocks => 'object',
            default => 'text',
        };
    }

    public function normalizeOperand(string $driver, string $kind, mixed $operand): string|int|float|bool|null
    {
        if (is_string($operand) && str_contains($operand, "\0")) {
            return null;
        }

        $normalized = match ($kind) {
            'boolean' => match (is_string($operand) ? strtolower(trim($operand)) : $operand) {
                true, 1, 1.0, 'true', '1', 'on', 'yes' => true,
                false, 0, 0.0, 'false', '0', 'off', 'no' => false,
                default => null,
            },
            'number', 'id' => $this->normalizeNumber($kind, $operand),
            'text' => is_string($operand) && trim($operand, " \t\n\r\v\f") !== '' ? $operand : null,
            default => null,
        };

        // MariaDB stores JSON numbers as text and compares them as exact decimals.
        if ($driver === 'mariadb' && in_array($kind, ['number', 'id'], true) && $normalized !== null
            && preg_match('/^-?[0-9]{1,35}(\.[0-9]{1,30})?$/D', json_encode($normalized, JSON_THROW_ON_ERROR)) !== 1) {
            return null;
        }

        return $normalized;
    }

    private function normalizeNumber(string $kind, mixed $operand): int|float|null
    {
        if (! is_numeric($operand)) {
            return null;
        }

        $number = 0 + $operand;
        if (! is_finite($number)
            || (is_float($number) && abs($number) >= 9_007_199_254_740_992)
            || ($kind === 'id' && (! is_int($number) || $number < 1))
        ) {
            return null;
        }

        return $number;
    }

    /**
     * @return array{literal-string, literal-string} JSON type and unquoted value expressions
     */
    private function jsonExpressions(string $driver): array
    {
        return match ($driver) {
            'sqlite' => [
                // Older SQLite versions can truncate extracted strings at an embedded NUL.
                "CASE WHEN json_valid(role_values.value) AND instr(role_values.value, char(92) || 'u0000') = 0 THEN json_type(role_values.value) END",
                "CASE WHEN json_valid(role_values.value) THEN json_extract(role_values.value, '$') END",
            ],
            'pgsql' => ['jsonb_typeof(role_values.value)', "(role_values.value #>> '{}')"],
            default => ['LOWER(JSON_TYPE(role_values.value))', 'JSON_UNQUOTE(role_values.value)'],
        };
    }

    /**
     * @param  literal-string  $valueType
     * @return literal-string
     */
    private function typeCheckSql(string $driver, string $kind, string $valueType): string
    {
        $types = match ($kind) {
            'text' => $driver === 'sqlite' ? "'text'" : "'string'",
            'boolean' => $driver === 'sqlite' ? "'true', 'false'" : "'boolean'",
            'number' => match ($driver) {
                'sqlite' => "'integer', 'real'",
                'pgsql' => "'number'",
                default => "'integer', 'double', 'decimal', 'unsigned integer'",
            },
            'id' => $driver === 'pgsql' ? "'number'" : "'integer', 'unsigned integer'",
            default => "'object'",
        };

        return "{$valueType} IN ({$types})";
    }

    /** @return literal-string A stored value has the expected type and an unambiguous representation. */
    public function validValueSql(string $driver, string $kind): string
    {
        [$valueType, $textValue] = $this->jsonExpressions($driver);
        $accepted = $this->typeCheckSql($driver, $kind, $valueType);

        if ($kind === 'text') {
            // Whitespace-only stored text is ambiguous in legacy rules. Do not grant on it.
            $accepted .= match ($driver) {
                'sqlite' => " AND TRIM({$textValue}, char(9, 10, 11, 12, 13, 32)) <> ''",
                'pgsql' => " AND BTRIM({$textValue}, chr(9) || chr(10) || chr(11) || chr(12) || chr(13) || chr(32)) <> ''",
                default => " AND TRIM(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$textValue}, char(9), ''), char(10), ''), char(13), ''), char(11), ''), char(12), '')) <> ''",
            };
        }

        if ($kind === 'object') {
            $accepted .= match ($driver) {
                'sqlite' => ' AND EXISTS (SELECT 1 FROM json_each(CASE WHEN json_valid(role_values.value) THEN role_values.value END))',
                'pgsql' => " AND role_values.value <> '{}'::jsonb",
                default => ' AND JSON_LENGTH(role_values.value) > 0',
            };
        }

        if ($kind === 'id') {
            $accepted .= match ($driver) {
                'sqlite' => " AND {$textValue} > 0",
                'pgsql' => " AND {$textValue} ~ '^[1-9][0-9]*$'",
                default => " AND {$textValue} REGEXP '^[1-9][0-9]*$'",
            };
        }

        if ($driver === 'sqlite' && $kind === 'number') {
            $accepted .= " AND {$textValue} BETWEEN -1.7976931348623157e308 AND 1.7976931348623157e308";
        }

        if ($driver === 'mariadb' && in_array($kind, ['number', 'id'], true)) {
            $accepted .= " AND {$textValue} REGEXP '^-?[0-9]{1,35}([.][0-9]{1,30})?$'";
        }

        return $accepted;
    }

    /**
     * Compare values without implicit SQL coercion or collation.
     *
     * @param  literal-string  $operandSql  The unquoted text operand or a normalized JSON scalar.
     * @return array{literal-string, literal-string}
     */
    public function comparisonSql(string $driver, string $kind, string $operandSql): array
    {
        [, $textValue] = $this->jsonExpressions($driver);

        if ($kind === 'text') {
            return [$this->exactTextSql($driver, $textValue), $this->exactTextSql($driver, $operandSql)];
        }

        return match ($driver) {
            'sqlite' => [$textValue, "json_extract({$operandSql}, '$')"],
            'pgsql' => ['role_values.value', "CAST({$operandSql} AS jsonb)"],
            'mariadb' => $kind === 'boolean'
                ? [$textValue, $operandSql]
                : [
                    "CAST(CASE WHEN {$textValue} REGEXP '^-?[0-9]{1,35}([.][0-9]{1,30})?$' THEN {$textValue} END AS DECIMAL(65,30))",
                    "CAST({$operandSql} AS DECIMAL(65,30))",
                ],
            default => ['role_values.value', "JSON_EXTRACT({$operandSql}, '$')"],
        };
    }

    /**
     * @param  literal-string  $expression
     * @return literal-string
     */
    public function exactTextSql(string $driver, string $expression): string
    {
        return match ($driver) {
            'sqlite' => "CAST({$expression} AS BLOB)",
            'pgsql' => "(CAST({$expression} AS text) COLLATE \"C\")",
            default => "CAST({$expression} AS BINARY)",
        };
    }
}
