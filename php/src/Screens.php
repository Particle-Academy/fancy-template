<?php

declare(strict_types=1);

namespace FancyTemplate;

/** App-owned screen fields and resolved template positions, SPEC.md 9.1. */
final class Screens
{
    private const UNSAFE = ['formatter', 'valueformatter', 'link', 'sublink', 'href', 'xlinkhref', 'xlink:href', 'src', 'srcset', 'srcdoc', 'action', 'formaction', 'poster', 'html', 'innerhtml', 'dangerouslysetinnerhtml', 'style', 'extracsstext'];

    private array $entries = [];

    private array $duplicates = [];

    /** One iterative boundary helper for Screens map order and JSON kinds. */
    public static function order(mixed $value, bool $deep = true): mixed
    {
        $pending = [[$value, 0]];
        $frames = [];
        $results = [];
        $nextId = 1;
        while ($pending !== []) {
            [$source, $id] = array_pop($pending);
            if (! is_array($source) && ! $source instanceof \stdClass) {
                $results[$id] = $source;

                continue;
            }
            $object = $source instanceof \stdClass || ! array_is_list($source);
            $members = $source instanceof \stdClass ? get_object_vars($source) : $source;
            $keys = array_keys($members);
            if ($object) {
                $indexes = array_filter($keys, static fn ($key): bool => preg_match('/^(0|[1-9][0-9]{0,9})$/D', (string) $key) === 1 && (float) $key < 4294967295);
                usort($indexes, static fn ($a, $b): int => (int) $a <=> (int) $b);
                $keys = [...$indexes, ...array_values(array_diff($keys, $indexes))];
            }
            $children = [];
            foreach ($keys as $key) {
                $childId = $nextId++;
                $children[$key] = $childId;
                if ($deep) {
                    $pending[] = [$members[$key], $childId];
                } else {
                    $results[$childId] = $members[$key];
                }
            }
            $frames[$id] = [$object, $children];
        }
        krsort($frames, SORT_NUMERIC);
        foreach ($frames as $id => [$object, $children]) {
            $out = [];
            foreach ($children as $key => $childId) {
                $out[$key] = $results[$childId];
                unset($results[$childId]);
            }
            $results[$id] = $object && array_is_list($out) ? (object) $out : $out;
        }

        return $results[0];
    }

    public static function ambiguousObject(mixed $value): bool
    {
        return $value instanceof \stdClass && get_object_vars($value) !== [] && array_is_list(get_object_vars($value));
    }

    private static function emptyObjectAlias(mixed $value): mixed
    {
        return $value === [] ? new \stdClass : $value;
    }

    /** Read aliases only at declared object positions in a fresh JSON tree. */
    public static function value(mixed $value, mixed $declaration): mixed
    {
        $pending = [[&$value, $declaration]];
        while ($pending !== []) {
            $job = array_pop($pending);
            $current = &$job[0];
            $decl = $job[1];
            if (! is_array($decl)) {
                unset($current, $job);

                continue;
            }
            if (($decl['type'] ?? null) === 'object') {
                $current = self::emptyObjectAlias($current);
                $properties = $decl['properties'] ?? null;
                if (Json::isObject($current, true) && Json::isObject($properties, true)) {
                    foreach (Json::members($properties) as $name => $child) {
                        if ($current instanceof \stdClass) {
                            $name = (string) $name;
                            if (property_exists($current, $name)) {
                                $pending[] = [&$current->{$name}, $child];
                            }
                        } elseif (array_key_exists($name, $current)) {
                            $pending[] = [&$current[$name], $child];
                        }
                    }
                }
            } elseif (($decl['type'] ?? null) === 'array' && Json::isList($current) && is_array($decl['items'] ?? null)) {
                foreach (array_keys($current) as $index) {
                    $pending[] = [&$current[$index], $decl['items']];
                }
            }
            unset($current, $job);
        }

        return $value;
    }

    public static function template(array $template): array
    {
        if (! array_key_exists('variables', $template)) {
            return $template;
        }
        $template['variables'] = self::emptyObjectAlias($template['variables']);
        if (! Json::isObject($template['variables'], true)) {
            return $template;
        }
        $variables = &$template['variables'];
        $pending = [];
        foreach (array_keys(Json::members($variables)) as $name) {
            if ($variables instanceof \stdClass) {
                $pending[] = [&$variables->{(string) $name}];
            } else {
                $pending[] = [&$variables[$name]];
            }
        }
        unset($variables);
        while ($pending !== []) {
            $job = array_pop($pending);
            $decl = &$job[0];
            if (! is_array($decl)) {
                unset($decl, $job);

                continue;
            }
            if (($decl['type'] ?? null) === 'object' && array_key_exists('properties', $decl)) {
                $decl['properties'] = self::emptyObjectAlias($decl['properties']);
                if (Json::isObject($decl['properties'], true)) {
                    foreach (array_keys(Json::members($decl['properties'])) as $name) {
                        if ($decl['properties'] instanceof \stdClass) {
                            $pending[] = [&$decl['properties']->{(string) $name}];
                        } else {
                            $pending[] = [&$decl['properties'][$name]];
                        }
                    }
                }
            } elseif (($decl['type'] ?? null) === 'array' && is_array($decl['items'] ?? null)) {
                $pending[] = [&$decl['items']];
            }
            foreach (['default', 'example'] as $key) {
                if (array_key_exists($key, $decl)) {
                    $decl[$key] = self::value($decl[$key], $decl);
                }
            }
            unset($decl, $job);
        }

        return $template;
    }

    public static function data(mixed $value, array $template): mixed
    {
        $variables = $template['variables'] ?? null;

        return self::value($value, ['type' => 'object', 'properties' => Json::isObject($variables, true) ? $variables : new \stdClass]);
    }

    public function __construct(private readonly array $rules, mixed $document)
    {
        $this->walk($document, '/document', [], null, true, false, false, false, false);
    }

    /** The option is ignored entirely by every other writer. */
    public static function options(mixed $template, array $options): ?array
    {
        if (! is_array($template) || ($template['writer'] ?? null) !== 'fancy-screens') {
            return null;
        }
        if (! array_key_exists('screenFields', $options)) {
            return [];
        }
        $given = $options['screenFields'];
        if ($given instanceof \stdClass) {
            $given = get_object_vars($given);
        }
        if (! is_array($given) || ($given !== [] && array_is_list($given))) {
            self::invalid('/screenFields');
        }
        $given = (array) self::order($given, false);
        foreach (array_keys($given) as $component) {
            if ((string) $component === '' || preg_match('/^[0-9]+$/D', (string) $component)) {
                self::invalid('/screenFields');
            }
        }
        $out = [];
        foreach ($given as $component => $rules) {
            $at = Json::pointer('/screenFields', $component);
            if ($rules instanceof \stdClass && get_object_vars($rules) === []) {
                $rules = [];
            }
            if (! is_array($rules) || ! array_is_list($rules)) {
                self::invalid($at);
            }
            $fields = [];
            foreach ($rules as $index => $rule) {
                $base = Json::pointer($at, $index);
                $objectRule = $rule instanceof \stdClass;
                if ($rule instanceof \stdClass) {
                    $rule = get_object_vars($rule);
                }
                if (! $objectRule && ! Json::isObject($rule, true)) {
                    self::invalid($base);
                }
                $rule = (array) self::order($rule, false);
                $path = $rule['path'] ?? null;
                if (! is_string($path) || $path === '') {
                    self::invalid(Json::pointer($base, 'path'));
                }
                $pattern = explode('.', $path);
                foreach ($pattern as $key) {
                    if ($key === '' || $key === '**' || self::unsafeKey($key)) {
                        self::invalid(Json::pointer($base, 'path'));
                    }
                }
                $encode = $rule['encode'] ?? null;
                if (! in_array($encode, ['text', 'markdown', 'value'], true)) {
                    self::invalid(Json::pointer($base, 'encode'));
                }
                if ($encode === 'value' && in_array($pattern[0], ['children', '*'], true)) {
                    self::invalid(Json::pointer($base, 'encode'));
                }
                foreach (array_keys($rule) as $key) {
                    if ($key !== 'path' && $key !== 'encode') {
                        self::invalid(Json::pointer($base, $key));
                    }
                }
                $fields[] = ['path' => $path, 'encode' => $encode, 'pattern' => $pattern];
            }
            $out[$component] = $fields;
        }

        return $out;
    }

    private static function invalid(string $path): never
    {
        throw new TemplateError('OPTION_FIELDS', $path);
    }

    private static function unsafeKey(string $key): bool
    {
        return in_array(strtolower($key), self::UNSAFE, true) || preg_match('/^on[A-Z]/', $key) === 1;
    }

    public static function number(int|float $value, string $path): int|float
    {
        if (abs($value) > 9007199254740991) {
            throw new TemplateError('VALUE_UNSAFE_NUMBER', $path);
        }

        return $value == 0 ? 0 : $value;
    }

    public function field(string $path): ?array
    {
        return $this->entries[$path]['field'] ?? null;
    }

    public function tokenError(string $path): string
    {
        return ($this->entries[$path]['unsafe'] ?? false) ? 'TOKEN_UNSAFE_FIELD' : 'TOKEN_FORBIDDEN_FIELD';
    }

    public function issue(string $path): ?string
    {
        return isset($this->duplicates[$path]) ? 'DIRECTIVE_DUPLICATE_ID' : null;
    }

    /** Walk the template once; repeated output always retains its template pointer. */
    private function walk(mixed $value, string $path, array $relative, ?string $component, bool $node, bool $repeated, bool $unsafe, bool $structural, bool $element): void
    {
        if (Json::isList($value)) {
            $childNode = $relative === ['children'];
            foreach ($value as $index => $item) {
                $this->walk($item, Json::pointer($path, $index), [...$relative, (string) $index], $component, $childNode, $repeated, $unsafe, $structural, true);
            }

            return;
        }
        if (is_array($value)) {
            $repeated = $repeated || ($element && array_key_exists('$each', $value));
            if ($element && array_key_exists('$value', $value)) {
                $content = $value['$value'];
                $at = Json::pointer($path, '$value');
                if (($value['$spread'] ?? null) === true && Json::isList($content)) {
                    foreach ($content as $index => $member) {
                        $this->walk($member, Json::pointer($at, $index), $relative, $component, $node, true, $unsafe, $structural, true);
                    }
                } else {
                    $this->walk($content, $at, $relative, $component, $node, $repeated, $unsafe, $structural, false);
                }

                return;
            }
            if ($node) {
                $component = is_string($value['type'] ?? null) ? $value['type'] : null;
                $relative = [];
                if ($repeated && array_key_exists('id', $value)) {
                    $id = $value['id'];
                    if (! is_string($id) || ! str_contains($id, '{{')) {
                        $this->duplicates[Json::pointer($path, 'id')] = true;
                    }
                }
            }
            foreach ($value as $key => $member) {
                $key = (string) $key;
                if (str_starts_with($key, '$')) {
                    continue;
                }
                $this->walk($member, Json::pointer($path, $key), [...$relative, $key], $component, false, $repeated, $unsafe || self::unsafeKey($key), $structural || ($node && in_array($key, ['id', 'type'], true)), false);
            }

            return;
        }
        $field = null;
        if (! $unsafe && ! $structural && $component !== null) {
            foreach ($this->rules[$component] ?? [] as $candidate) {
                if (count($candidate['pattern']) !== count($relative)) {
                    continue;
                }
                $matches = true;
                foreach ($candidate['pattern'] as $index => $key) {
                    if ($key !== '*' && $key !== $relative[$index]) {
                        $matches = false;
                        break;
                    }
                }
                if ($matches) {
                    $field = $candidate;
                    break;
                }
            }
        }
        $this->entries[$path] = ['field' => $field, 'unsafe' => $unsafe];
    }
}
