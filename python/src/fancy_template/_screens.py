"""App-owned schema fields, typed values and resolved paths (SPEC.md 9.1)."""

from __future__ import annotations

from typing import Any, NoReturn

from ._errors import TemplateError
from ._json import pointer

ScreenRules = dict[str, list[dict[str, Any]]]
_ASCII_LOWER = str.maketrans("ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz")
_UNSAFE = frozenset(
    {
        "formatter",
        "valueformatter",
        "link",
        "sublink",
        "href",
        "xlinkhref",
        "xlink:href",
        "src",
        "srcset",
        "srcdoc",
        "action",
        "formaction",
        "poster",
        "html",
        "innerhtml",
        "dangerouslysetinnerhtml",
        "style",
        "extracsstext",
    }
)


def _unsafe_key(key: str) -> bool:
    return key.translate(_ASCII_LOWER) in _UNSAFE or (len(key) > 2 and key.startswith("on") and "A" <= key[2] <= "Z")


def _invalid(path: str) -> NoReturn:
    raise TemplateError("OPTION_FIELDS", path)


def screen_rules(template: Any, options: dict[str, Any] | None) -> ScreenRules | None:
    """Normalize a fresh list per call, without reading it for other writers."""
    if not isinstance(template, dict) or template.get("writer") != "fancy-screens":
        return None
    if options is None or "screenFields" not in options:
        return {}
    given = options["screenFields"]
    if isinstance(given, list) and not given:
        return {}
    if not isinstance(given, dict):
        _invalid("/screenFields")
    result: ScreenRules = {}
    for component, raw in given.items():
        if not isinstance(component, str) or not component or all("0" <= ch <= "9" for ch in component):
            _invalid("/screenFields")
        at = pointer("/screenFields", component)
        rules = [] if isinstance(raw, dict) and not raw else raw
        if not isinstance(rules, list):
            _invalid(at)
        fields: list[dict[str, Any]] = []
        for index, rule in enumerate(rules):
            base = pointer(at, index)
            if not isinstance(rule, dict):
                _invalid(base)
            path = rule.get("path")
            if not isinstance(path, str) or not path:
                _invalid(pointer(base, "path"))
            pattern = path.split(".")
            if any(not key or key == "**" or _unsafe_key(key) for key in pattern):
                _invalid(pointer(base, "path"))
            encode = rule.get("encode")
            if encode not in ("text", "markdown", "value"):
                _invalid(pointer(base, "encode"))
            if encode == "value" and pattern[0] in ("children", "*"):
                _invalid(pointer(base, "encode"))
            for key in rule:
                if key not in ("path", "encode"):
                    _invalid(pointer(base, key))
            fields.append({"path": path, "encode": encode, "pattern": pattern})
        result[component] = fields
    return result


def screen_number(value: int | float, path: str) -> int | float:
    if abs(value) > 9007199254740991:
        raise TemplateError("VALUE_UNSAFE_NUMBER", path)
    return 0 if value == 0 else value


class Screens:
    """Index template pointers, not expanded output or data. Props never open a node scope."""

    def __init__(self, rules: ScreenRules, document: Any) -> None:
        self._entries: dict[str, tuple[dict[str, Any] | None, bool]] = {}
        self._duplicates: set[str] = set()
        self._rules = rules
        self._index(document)

    def field(self, path: str) -> dict[str, Any] | None:
        return self._entries.get(path, (None, False))[0]

    def token_error(self, path: str) -> str:
        return "TOKEN_UNSAFE_FIELD" if self._entries.get(path, (None, False))[1] else "TOKEN_FORBIDDEN_FIELD"

    def issue(self, path: str) -> str | None:
        return "DIRECTIVE_DUPLICATE_ID" if path in self._duplicates else None

    def _index(self, document: Any) -> None:
        # Iterative: an app-overridden depth must not spend the Python call stack.
        pending: list[tuple[Any, str, list[str], str | None, bool, bool, bool, bool, bool]] = [
            (document, "/document", [], None, True, False, False, False, False)
        ]
        while pending:
            value, path, relative, component, node, repeated, unsafe, structural, element = pending.pop()
            if isinstance(value, list):
                child_node = relative == ["children"]
                for index, item in enumerate(value):
                    pending.append(
                        (
                            item,
                            pointer(path, index),
                            [*relative, str(index)],
                            component,
                            child_node,
                            repeated,
                            unsafe,
                            structural,
                            True,
                        )
                    )
                continue
            if isinstance(value, dict):
                repeated = repeated or (element and "$each" in value)
                if element and "$value" in value:
                    content = value["$value"]
                    at = pointer(path, "$value")
                    if value.get("$spread") is True and isinstance(content, list):
                        for index, member in enumerate(content):
                            pending.append(
                                (member, pointer(at, index), relative, component, node, True, unsafe, structural, True)
                            )
                    else:
                        pending.append((content, at, relative, component, node, repeated, unsafe, structural, False))
                    continue
                if node:
                    kind = value.get("type")
                    component = kind if isinstance(kind, str) else None
                    relative = []
                    if repeated and "id" in value:
                        node_id = value["id"]
                        if not isinstance(node_id, str) or "{{" not in node_id:
                            self._duplicates.add(pointer(path, "id"))
                for key, member in value.items():
                    if key.startswith("$"):
                        continue
                    pending.append(
                        (
                            member,
                            pointer(path, key),
                            [*relative, key],
                            component,
                            False,
                            repeated,
                            unsafe or _unsafe_key(key),
                            structural or (node and key in ("id", "type")),
                            False,
                        )
                    )
                continue
            field = None
            if not unsafe and not structural and component is not None:
                for candidate in self._rules.get(component, []):
                    pattern = candidate["pattern"]
                    if len(pattern) == len(relative) and all(
                        key == "*" or key == relative[index] for index, key in enumerate(pattern)
                    ):
                        field = candidate
                        break
            self._entries[path] = field, unsafe
