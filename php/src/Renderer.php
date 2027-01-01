<?php

declare(strict_types=1);

namespace FancyTemplate;

use FancyExpr\Expr;

/**
 * Template + validated, defaulted data -> writer document (SPEC.md sections 6-10).
 *
 * Runs only on a template that passed inspect and data that passed
 * validateData, so it does not re-check what those guarantee; it checks what
 * only data can decide (absent paths, non-scalars, filter inputs, {page} in a
 * band value) and the output bounds, counted AS the output is produced so that
 * an oversized result is refused before it is built rather than after.
 */
final class Renderer
{
    /**
     * A writer's band field, the grammar last-word's `Schema::FIELD_TOKEN` and
     * fine-print's share. Run over a VALUE, never over template text; a value
     * holding one is refused (SPEC.md section 9).
     */
    private const BAND_FIELD = '/\{(?:(?:page|pages|section|sectionpages|author|title|filename)|(?:date|time)(?::[^{}"\\\\]+)?)\}/';

    private int $iterations = 0;

    private int $nodes = 0;

    private int $bytes = 0;

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $variables  the declarations, for a cell's declared-date rule
     */
    private function __construct(
        private readonly Profile $profile,
        private readonly array $data,
        private readonly array $variables,
        private readonly Limits $limits,
    ) {}

    /**
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    public static function run(array|\stdClass $document, array $data, array $variables, Profile $profile, Limits $limits): array|\stdClass
    {
        $self = new self($profile, $data, $variables, $limits);
        $self->count(null);

        return $document instanceof \stdClass ? $document : $self->object($document, '/document', [], []);
    }

    /** CommonMark: a backslash before every ASCII punctuation character (SPEC.md section 9). */
    public static function escapeMarkdown(string $s): string
    {
        $out = '';
        $n = strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $c = $s[$i];
            $o = ord($c);
            $punct = ($o >= 33 && $o <= 47) || ($o >= 58 && $o <= 64) || ($o >= 91 && $o <= 96) || ($o >= 123 && $o <= 126);
            $out .= $punct ? '\\'.$c : $c;
        }

        return $out;
    }

    /** `& < > " '` as entities (SPEC.md section 9). */
    public static function escapeHtml(string $s): string
    {
        return strtr($s, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;', "'" => '&#39;']);
    }

    /**
     * @param  array<string, mixed>  $object
     * @param  list<string>  $segments
     * @param  list<array<string, mixed>>  $frames
     * @return array<string, mixed>
     */
    private function object(array $object, string $path, array $segments, array $frames): array
    {
        $out = [];
        foreach ($object as $key => $value) {
            if (is_string($key) && str_starts_with($key, '$')) {
                continue;
            }
            $out[$key] = $this->value($value, Json::pointer($path, $key), [...$segments, (string) $key], $frames, $object);
        }

        return $out;
    }

    /**
     * @param  list<string>  $segments
     * @param  list<array<string, mixed>>  $frames
     * @param  array<string, mixed>|null  $parent  the object holding this value, for a markup field's `format`
     */
    private function value(mixed $value, string $path, array $segments, array $frames, ?array $parent = null): mixed
    {
        if (is_string($value)) {
            $out = $this->string($value, $path, $segments, $frames, $parent);
            if (is_array($out)) {
                // A cell wrapper: one object and one string (SPEC.md section 10).
                $this->count(null);
                $this->count($out['value']);
            } else {
                $this->count($out);
            }

            return $out;
        }
        if (! is_array($value)) {
            if ($this->profile->writer === 'fancy-screens' && Screens::ambiguousObject($value)) {
                throw new TemplateError('TEMPLATE_OBJECT_KEYS', $path);
            }
            if ((is_int($value) || is_float($value)) && ($this->profile->field($segments, $path)['encode'] ?? null) === 'value') {
                $value = Screens::number($value, $path);
            }
            $this->count($value);

            return $value;
        }
        $this->count(null);
        if (! array_is_list($value)) {
            return $this->object($value, $path, $segments, $frames);
        }

        $out = [];
        foreach ($value as $i => $item) {
            $this->element($item, Json::pointer($path, $i), [...$segments, (string) $i], $frames, $out);
        }

        return $out;
    }

    /**
     * One element of an array, appended to $out: itself, or what its directives
     * expand to. A spread's elements come back through here one by one, at the
     * spread's own profile segments, so each is an element of the PARENT array
     * (SPEC.md section 8, `$spread`).
     *
     * @param  list<string>  $segments  the element's profile path
     * @param  list<array<string, mixed>>  $frames
     * @param  list<mixed>  $out
     */
    private function element(mixed $item, string $at, array $segments, array $frames, array &$out): void
    {
        if (! Json::isObject($item) || $item === [] || ! $this->hasDirectives($item)) {
            $out[] = $this->value($item, $at, $segments, $frames);

            return;
        }
        $isSplice = array_key_exists('$value', $item);
        $isSpread = $isSplice && ($item['$spread'] ?? null) === true;
        foreach ($this->expand($item, $at, $frames) as $innerFrames) {
            if ($isSpread) {
                // Neither the spread object nor its $value array is output.
                foreach ($item['$value'] as $j => $member) {
                    $this->element($member, Json::pointer(Json::pointer($at, '$value'), $j), $segments, $innerFrames, $out);
                }

                continue;
            }
            if ($isSplice) {
                // The splice object is not output: each copy is $value,
                // rendered at the element's path (SPEC.md section 8).
                $out[] = $this->value($item['$value'], Json::pointer($at, '$value'), $segments, $innerFrames);

                continue;
            }
            $this->count(null);
            $out[] = $this->object($item, $at, $segments, $innerFrames);
        }
    }

    /** @param  array<string, mixed>  $item */
    private function hasDirectives(array $item): bool
    {
        foreach ($item as $key => $_) {
            if (is_string($key) && str_starts_with($key, '$')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The frames each copy of a directive element renders with: one per kept
     * `$each` element, or one (or none) for a lone `$if`.
     *
     * @param  array<string, mixed>  $item
     * @param  list<array<string, mixed>>  $frames
     * @return iterable<list<array<string, mixed>>>
     */
    private function expand(array $item, string $path, array $frames): iterable
    {
        if (! array_key_exists('$each', $item)) {
            if ($this->condition($item['$if'], $frames)) {
                yield $frames;
            }

            return;
        }

        $at = Json::pointer($path, '$each');
        $steps = Scanner::pathOnly($item['$each']);
        $list = $this->resolve($steps, $frames);
        if ($list === Absent::Value) {
            throw new TemplateError('TEMPLATE_MISSING', $at, implode('.', $steps));
        }
        if (! Json::isList($list)) {
            throw new TemplateError('DIRECTIVE_NOT_ARRAY', $at, implode('.', $steps));
        }

        $as = $item['$as'] ?? 'item';
        [, $decl] = Inspector::declAt($steps, $frames, $this->variables);
        $itemsDecl = is_array($decl) ? ($decl['items'] ?? null) : null;
        $last = count($list) - 1;
        foreach ($list as $index => $element) {
            if (++$this->iterations > $this->limits->iterations) {
                throw new TemplateError('RENDER_TOO_MANY_ITERATIONS', $at);
            }
            $inner = [...$frames, ['name' => $as, 'decl' => $itemsDecl, 'value' => $element, '$index' => $index, '$first' => $index === 0, '$last' => $index === $last]];
            if (array_key_exists('$if', $item) && ! $this->condition($item['$if'], $inner)) {
                continue;
            }
            yield $inner;
        }
    }

    /** @param  list<array<string, mixed>>  $frames */
    private function condition(string $expression, array $frames): bool
    {
        $context = $this->data;
        foreach ($frames as $frame) {
            $context[$frame['name']] = $frame['value'];
        }
        if ($frames !== []) {
            $innermost = $frames[count($frames) - 1];
            foreach (Scanner::LOOP_HEADS as $head) {
                $context[$head] = $innermost[$head];
            }
        }

        // Parsed and bounded at inspect; fancy-expr never reaches the host.
        return Expr::truthy(Expr::evaluate($expression, $context));
    }

    /**
     * @param  list<string>  $steps
     * @param  list<array<string, mixed>>  $frames
     */
    private function resolve(array $steps, array $frames): mixed
    {
        return self::lookup($steps, $frames, $this->data);
    }

    /**
     * One token of an office file as text (SPEC.md section 12.6): resolved
     * against the data (no loop frames: a file has no directives), filtered,
     * stringified as a `text` field would be. Absent is TEMPLATE_MISSING,
     * never an empty string. Throws TemplateError with an empty path; the
     * caller adds the location.
     *
     * @param  array<string, mixed>  $token  a scanner token part
     * @param  array<string, mixed>  $data  validated, defaulted data
     *
     * @throws TemplateError
     */
    public static function tokenText(array $token, array $data): string
    {
        $value = isset($token['path']) ? self::lookup($token['path'], [], $data) : $token['literal'];
        foreach ($token['filters'] as $filter) {
            $value = Filters::apply($filter, $value);
        }
        if ($value === Absent::Value) {
            throw new TemplateError('TEMPLATE_MISSING', '');
        }

        return Filters::scalarText($value);
    }

    /**
     * @param  list<string>  $steps
     * @param  list<array<string, mixed>>  $frames
     * @param  array<string, mixed>  $data
     */
    private static function lookup(array $steps, array $frames, array $data): mixed
    {
        $head = $steps[0];
        if (in_array($head, Scanner::LOOP_HEADS, true)) {
            return $frames === [] ? Absent::Value : $frames[count($frames) - 1][$head];
        }

        $value = Absent::Value;
        for ($f = count($frames) - 1; $f >= 0; $f--) {
            if ($frames[$f]['name'] === $head) {
                $value = $frames[$f]['value'];
                break;
            }
        }
        if ($value === Absent::Value) {
            if (! array_key_exists($head, $data)) {
                return Absent::Value;
            }
            $value = $data[$head];
        }

        foreach (array_slice($steps, 1) as $step) {
            $objectKind = $value instanceof \stdClass;
            if ($objectKind) {
                $value = get_object_vars($value);
            }
            if (! is_array($value)) {
                return Absent::Value;
            }
            if (! $objectKind && array_is_list($value)) {
                if (! ctype_digit($step) || ! array_key_exists((int) $step, $value)) {
                    return Absent::Value;
                }
                $value = $value[(int) $step];

                continue;
            }
            if (! array_key_exists($step, $value)) {
                return Absent::Value;
            }
            $value = $value[$step];
        }

        return $value;
    }

    /**
     * A string's rendered value: a string, or for a `cell` field a typed scalar
     * or the `{value: s}` wrapper.
     *
     * @param  list<string>  $segments
     * @param  list<array<string, mixed>>  $frames
     * @param  array<string, mixed>|null  $parent
     */
    private function string(string $text, string $path, array $segments, array $frames, ?array $parent): mixed
    {
        if (! str_contains($text, '{{')) {
            return $text;
        }

        $field = $this->profile->field($segments, $path);
        if ($field === null) {
            throw new TemplateError($this->profile->tokenError($path), $path);
        }
        $parts = Scanner::tokenize($text, $this->limits->tokenLength);
        $format = $field['encode'] === 'markdown' ? 'markdown' : ($field['encode'] === 'markup' ? ($parent['format'] ?? null) : null);
        $out = '';
        $fieldBytes = 0;
        $remaining = function () use (&$fieldBytes): int {
            return $this->limits->outputBytes - $this->bytes - $fieldBytes;
        };
        $append = function (string $part) use (&$out, &$fieldBytes): void {
            $length = strlen($part);
            if ($length > $this->limits->outputBytes - $this->bytes - $fieldBytes) {
                throw new TemplateError('RENDER_TOO_LARGE', '');
            }
            $out .= $part;
            $fieldBytes += $length;
        };

        foreach ($parts as $part) {
            if (isset($part['text'])) {
                $append($part['text']);

                continue;
            }
            $variable = isset($part['path']) ? implode('.', $part['path']) : null;
            $value = isset($part['path']) ? $this->resolve($part['path'], $frames) : $part['literal'];

            try {
                foreach ($part['filters'] as $filter) {
                    $value = Filters::apply($filter, $value, $remaining());
                }
                if ($value === Absent::Value) {
                    throw new TemplateError('TEMPLATE_MISSING', '');
                }
                if ($field['encode'] === 'value' && count($parts) === 1) {
                    if (Screens::ambiguousObject($value)) {
                        throw new TemplateError('TEMPLATE_OBJECT_KEYS', $path);
                    }
                    if (is_int($value) || is_float($value)) {
                        return Screens::number($value, $path);
                    }
                    if (is_string($value) || is_bool($value)) {
                        return $value;
                    }
                    throw new TemplateError('TEMPLATE_NOT_SCALAR', '');
                }
                if ($field['encode'] === 'image') {
                    $type = Json::imageType($value);
                    if (! in_array($type, $field['mime'], true)) {
                        throw new TemplateError('VALUE_IMAGE_TYPE', '');
                    }

                    return $value;
                }
                if ($field['encode'] === 'cell' && count($parts) === 1) {
                    $kept = $this->typedCell($value, $part['path'] ?? null, $frames);
                    if ($kept !== Absent::Value) {
                        return $kept;
                    }
                }
                $piece = Filters::scalarText($value);
            } catch (TemplateError $e) {
                if ($e->errorCode === 'RENDER_TOO_LARGE') {
                    throw $e;
                }
                throw new TemplateError($e->errorCode, $path, $variable);
            }

            if ($field['encode'] === 'band' && preg_match(self::BAND_FIELD, $piece) === 1) {
                throw new TemplateError('VALUE_PAGE_FIELD', $path, $variable);
            }
            $this->checkEscapedPiece($piece, $format, $remaining());
            $append(match ($format) {
                'markdown' => self::escapeMarkdown($piece),
                'html' => self::escapeHtml($piece),
                default => $piece,
            });
        }

        // Every other cell result is wrapped, so user data can never become a
        // formula: holy-sheet promotes a BARE string starting with "=" and takes
        // {value: s} as literal text (template/profiles 0201).
        return $field['encode'] === 'cell' ? ['value' => $out] : $out;
    }

    /**
     * A whole token in a cell keeps a number or a boolean, and a string that is
     * a valid `date` (SPEC.md section 3) when its path is DECLARED `date`.
     * Absent::Value when the result is to be wrapped. A valid date cannot begin
     * with "=", so nothing kept bare here can become a formula.
     *
     * @param  list<string>|null  $steps
     * @param  list<array<string, mixed>>  $frames
     */
    private function typedCell(mixed $value, ?array $steps, array $frames): mixed
    {
        if (is_int($value) || is_float($value) || is_bool($value)) {
            return $value;
        }
        if (! is_string($value) || $steps === null || Dates::parse($value) === null) {
            return Absent::Value;
        }
        [$found, $decl] = Inspector::declAt($steps, $frames, $this->variables);

        return $found && is_array($decl) && ($decl['type'] ?? null) === 'date' ? $value : Absent::Value;
    }

    /** Refuse an escaped expansion before constructing it. */
    private function checkEscapedPiece(string $piece, mixed $format, int $available): void
    {
        $size = strlen($piece);
        if ($size > $available) {
            throw new TemplateError('RENDER_TOO_LARGE', '');
        }
        if ($format !== 'markdown' && $format !== 'html') {
            return;
        }
        $html = ['&' => 4, '<' => 3, '>' => 3, '"' => 5, "'" => 4];
        for ($i = 0, $n = strlen($piece); $i < $n; $i++) {
            $c = ord($piece[$i]);
            $size += $format === 'html' ? ($html[$piece[$i]] ?? 0)
                : (int) (($c >= 33 && $c <= 47) || ($c >= 58 && $c <= 64) || ($c >= 91 && $c <= 96) || ($c >= 123 && $c <= 126));
            if ($size > $available) {
                throw new TemplateError('RENDER_TOO_LARGE', '');
            }
        }
    }

    /** One output value; a string also adds its bytes (SPEC.md section 10). */
    private function count(mixed $value): void
    {
        if (++$this->nodes > $this->limits->outputNodes) {
            throw new TemplateError('RENDER_TOO_MANY_NODES', '');
        }
        if (is_string($value)) {
            $this->bytes += strlen($value);
            if ($this->bytes > $this->limits->outputBytes) {
                throw new TemplateError('RENDER_TOO_LARGE', '');
            }
        }
    }
}
