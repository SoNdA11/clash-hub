<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Server-side input validation. Collects every field error, then validate()
 * throws a 422 with all of them so the UI can show them next to each field.
 */
final class Validator
{
    private array $errors = [];

    public function __construct(private readonly array $input)
    {
    }

    public function has(string $field): bool
    {
        return array_key_exists($field, $this->input);
    }

    public function string(string $field, int $min = 0, int $max = 255, bool $required = true, ?string $pattern = null, string $default = ''): string
    {
        $v = $this->input[$field] ?? null;
        if ($v === null || $v === '') {
            if ($required && $min > 0) {
                $this->errors[$field] = 'This field is required.';
            }
            return $default;
        }
        if (!is_string($v) && !is_int($v)) {
            $this->errors[$field] = 'Must be text.';
            return $default;
        }
        $v = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $v) ?? '');
        $len = mb_strlen($v);
        if ($len < $min) {
            $this->errors[$field] = "Must be at least $min characters.";
        } elseif ($len > $max) {
            $this->errors[$field] = "Must be at most $max characters.";
        } elseif ($pattern !== null && !preg_match($pattern, $v)) {
            $this->errors[$field] = 'Invalid format.';
        }
        return $v;
    }

    public function int(string $field, int $min = PHP_INT_MIN, int $max = PHP_INT_MAX, bool $required = true, ?int $default = null): ?int
    {
        $v = $this->input[$field] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                $this->errors[$field] = 'This field is required.';
            }
            return $default;
        }
        if (filter_var($v, FILTER_VALIDATE_INT) === false) {
            $this->errors[$field] = 'Must be a whole number.';
            return $default;
        }
        $v = (int) $v;
        if ($v < $min || $v > $max) {
            $this->errors[$field] = "Must be between $min and $max.";
        }
        return $v;
    }

    /** @param list<string> $allowed */
    public function enum(string $field, array $allowed, bool $required = true): ?string
    {
        $v = $this->input[$field] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                $this->errors[$field] = 'This field is required.';
            }
            return null;
        }
        if (!is_string($v) || !in_array($v, $allowed, true)) {
            $this->errors[$field] = 'Invalid option.';
            return null;
        }
        return $v;
    }

    public function bool(string $field, bool $default = false): bool
    {
        $v = $this->input[$field] ?? $default;
        return filter_var($v, FILTER_VALIDATE_BOOL);
    }

    /** @return list<int> */
    public function intList(string $field, int $maxItems = 50): array
    {
        $v = $this->input[$field] ?? [];
        if (!is_array($v) || count($v) > $maxItems) {
            $this->errors[$field] = 'Invalid list.';
            return [];
        }
        $out = [];
        foreach ($v as $item) {
            if (filter_var($item, FILTER_VALIDATE_INT) === false) {
                $this->errors[$field] = 'Invalid list.';
                return [];
            }
            $out[] = (int) $item;
        }
        return array_values(array_unique($out));
    }

    public function array(string $field): array
    {
        $v = $this->input[$field] ?? [];
        if (!is_array($v)) {
            $this->errors[$field] = 'Invalid value.';
            return [];
        }
        return $v;
    }

    public function addError(string $field, string $message): void
    {
        $this->errors[$field] = $message;
    }

    public function validate(): void
    {
        if ($this->errors) {
            throw new HttpException(422, 'Please fix the highlighted fields.', ['errors' => $this->errors]);
        }
    }
}
