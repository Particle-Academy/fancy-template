"""Template + validated, defaulted data -> writer document (SPEC.md sections 6-10).

Runs only on a template that passed inspect and data that passed validate_data,
so it does not re-check what those guarantee; it checks what only data can
decide (absent paths, non-scalars, filter inputs, {page} in a band value) and
the output bounds, counted AS the output is produced so that an oversized result
is refused before it is built rather than after.
"""

from __future__ import annotations

import re
from collections.abc import Callable, Iterator
from typing import Any

from fancy_expr import evaluate, truthy

from ._dates import parse_date
from ._errors import TemplateError
from ._filters import ABSENT, apply_filter, scalar_text
from ._inspector import resolve_decl
from ._json import image_type, is_number, pointer, utf8_length
from ._limits import Limits
from ._profile import Profile
from ._scanner import LOOP_HEADS, is_digits, path_only, tokenize
from ._screens import ambiguous_screen_object, screen_number

# A writer's band field, the grammar last-word's Schema::FIELD_TOKEN and
# fine-print's share. Run over a VALUE, never over template text; a value holding
# one is refused (SPEC.md section 9).
BAND_FIELD = re.compile(
    r'\{(?:(?:page|pages|section|sectionpages|author|title|filename)|(?:date|time)(?::[^{}"\\]+)?)\}'
)


def escape_markdown(s: str) -> str:
    """CommonMark: a backslash before every ASCII punctuation character (SPEC.md section 9)."""
    out = []
    for ch in s:
        o = ord(ch)
        punct = 33 <= o <= 47 or 58 <= o <= 64 or 91 <= o <= 96 or 123 <= o <= 126
        out.append("\\" + ch if punct else ch)
    return "".join(out)


_HTML = {"&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;"}


def escape_html(s: str) -> str:
    return "".join(_HTML.get(ch, ch) for ch in s)


def _identity(s: str) -> str:
    return s


class Renderer:
    def __init__(self, profile: Profile, data: dict[str, Any], variables: dict[str, Any], limits: Limits) -> None:
        self.profile = profile
        self.data = data
        self.variables = variables
        self.limits = limits
        self.iterations = 0
        self.nodes = 0
        self.bytes = 0

    @classmethod
    def run(
        cls, document: dict[str, Any], data: dict[str, Any], variables: dict[str, Any], profile: Profile, limits: Limits
    ) -> dict[str, Any]:
        self = cls(profile, data, variables, limits)
        self._count(None)
        return self._object(document, "/document", [], [])

    def _object(
        self, obj: dict[str, Any], path: str, segments: list[str], frames: list[dict[str, Any]]
    ) -> dict[str, Any]:
        out: dict[str, Any] = {}
        for key, value in obj.items():
            if key.startswith("$"):
                continue
            out[key] = self._value(value, pointer(path, key), [*segments, key], frames, obj)
        return out

    def _value(
        self, value: Any, path: str, segments: list[str], frames: list[dict[str, Any]], parent: dict[str, Any] | None
    ) -> Any:
        if isinstance(value, str):
            out = self._string(value, path, segments, frames, parent)
            if isinstance(out, dict):
                # A cell wrapper: one object and one string (SPEC.md section 10).
                self._count(None)
                self._count(out["value"])
            else:
                self._count(out)
            return out
        if not isinstance(value, (dict, list)):
            field = self.profile.field(segments, path)
            if is_number(value) and field is not None and field["encode"] == "value":
                value = screen_number(value, path)
            self._count(value)
            return value
        self._count(None)
        if isinstance(value, dict):
            return self._object(value, path, segments, frames)

        result: list[Any] = []
        for i, item in enumerate(value):
            self._element(item, pointer(path, i), [*segments, str(i)], frames, result)
        return result

    def _element(
        self, item: Any, at: str, segments: list[str], frames: list[dict[str, Any]], result: list[Any]
    ) -> None:
        """One element of an array, appended to ``result``.

        Itself, or what its directives expand to. A spread's elements come back
        through here one by one, at the spread's own profile segments, so each
        is an element of the PARENT array (SPEC.md section 8, ``$spread``).
        """
        if not isinstance(item, dict) or not any(k.startswith("$") for k in item):
            result.append(self._value(item, at, segments, frames, None))
            return
        is_splice = "$value" in item
        is_spread = is_splice and item.get("$spread") is True
        for inner in self._expand(item, at, frames):
            if is_spread:
                # Neither the spread object nor its $value array is output.
                base = pointer(at, "$value")
                for j, member in enumerate(item["$value"]):
                    self._element(member, pointer(base, j), segments, inner, result)
                continue
            if is_splice:
                # The splice object is not output: each copy is $value,
                # rendered at the element's path (SPEC.md section 8).
                result.append(self._value(item["$value"], pointer(at, "$value"), segments, inner, None))
                continue
            self._count(None)
            result.append(self._object(item, at, segments, inner))

    def _expand(self, item: dict[str, Any], path: str, frames: list[dict[str, Any]]) -> Iterator[list[dict[str, Any]]]:
        """The frames each copy of a directive element renders with.

        A generator on purpose: iterations are counted as copies are rendered,
        interleaved, exactly as the other legs count them, so the same template
        fails with the same code.
        """
        if "$each" not in item:
            if self._condition(item["$if"], frames):
                yield frames
            return

        at = pointer(path, "$each")
        steps = path_only(item["$each"])
        assert steps is not None
        lst = self._resolve(steps, frames)
        if lst is ABSENT:
            raise TemplateError("TEMPLATE_MISSING", at, ".".join(steps))
        if not isinstance(lst, list):
            raise TemplateError("DIRECTIVE_NOT_ARRAY", at, ".".join(steps))

        as_name = item.get("$as")
        if as_name is None:
            as_name = "item"
        _, decl = resolve_decl(steps, frames, self.variables)
        items_decl = decl.get("items") if isinstance(decl, dict) else None
        last = len(lst) - 1
        for index, element in enumerate(lst):
            self.iterations += 1
            if self.iterations > self.limits.iterations:
                raise TemplateError("RENDER_TOO_MANY_ITERATIONS", at)
            inner = [
                *frames,
                {
                    "name": as_name,
                    "decl": items_decl,
                    "value": element,
                    "$index": index,
                    "$first": index == 0,
                    "$last": index == last,
                },
            ]
            if "$if" in item and not self._condition(item["$if"], inner):
                continue
            yield inner

    def _condition(self, expression: str, frames: list[dict[str, Any]]) -> bool:
        context = dict(self.data)
        for frame in frames:
            context[frame["name"]] = frame["value"]
        if frames:
            innermost = frames[-1]
            for head in LOOP_HEADS:
                context[head] = innermost[head]
        # Parsed and bounded at inspect; fancy-expr never reaches the host.
        return bool(truthy(evaluate(expression, context)))

    def _resolve(self, steps: list[str], frames: list[dict[str, Any]]) -> Any:
        head = steps[0]
        if head in LOOP_HEADS:
            return frames[-1][head] if frames else ABSENT

        value: Any = ABSENT
        for frame in reversed(frames):
            if frame["name"] == head:
                value = frame["value"]
                break
        if value is ABSENT:
            if head not in self.data:
                return ABSENT
            value = self.data[head]

        for step in steps[1:]:
            if isinstance(value, list):
                if not is_digits(step):
                    return ABSENT
                index = int(step)
                if index >= len(value):
                    return ABSENT
                value = value[index]
                continue
            if not isinstance(value, dict) or step not in value:
                return ABSENT
            value = value[step]
        return value

    def _string(
        self, text: str, path: str, segments: list[str], frames: list[dict[str, Any]], parent: dict[str, Any] | None
    ) -> Any:
        if "{{" not in text:
            return text

        field = self.profile.field(segments, path)
        if field is None:
            raise TemplateError(self.profile.token_error(path), path)
        parts = tokenize(text, self.limits.token_length)
        escape = self._escaper(field, parent)
        out: list[str] = []
        field_bytes = 0

        def remaining() -> int:
            return self.limits.output_bytes - self.bytes - field_bytes

        def append(part: str) -> None:
            nonlocal field_bytes
            size = utf8_length(part)
            if size > remaining():
                raise TemplateError("RENDER_TOO_LARGE", "")
            out.append(part)
            field_bytes += size

        for part in parts:
            if "text" in part:
                append(part["text"])
                continue
            variable = ".".join(part["path"]) if "path" in part else None
            value = self._resolve(part["path"], frames) if "path" in part else part["literal"]

            try:
                for filt in part["filters"]:
                    value = apply_filter(filt, value, remaining())
                if value is ABSENT:
                    raise TemplateError("TEMPLATE_MISSING", "")
                if field["encode"] == "value" and len(parts) == 1:
                    if ambiguous_screen_object(value):
                        raise TemplateError("TEMPLATE_OBJECT_KEYS", path)
                    if is_number(value):
                        return screen_number(value, path)
                    if isinstance(value, (str, bool)):
                        return value
                    raise TemplateError("TEMPLATE_NOT_SCALAR", "")
                if field["encode"] == "image":
                    if image_type(value) not in field["mime"]:
                        raise TemplateError("VALUE_IMAGE_TYPE", "")
                    return value
                if field["encode"] == "cell" and len(parts) == 1:
                    kept = self._typed_cell(value, part.get("path"), frames)
                    if kept is not ABSENT:
                        return kept
                piece = scalar_text(value)
            except TemplateError as e:
                if e.code == "RENDER_TOO_LARGE":
                    raise
                raise TemplateError(e.code, path, variable) from None

            if field["encode"] == "band" and BAND_FIELD.search(piece):
                raise TemplateError("VALUE_PAGE_FIELD", path, variable)
            append(self._escaped_piece(piece, escape, remaining()))

        # Every other cell result is wrapped, so user data can never become a
        # formula: holy-sheet promotes a BARE string starting with "=" and takes
        # {value: s} as literal text (template/profiles 0201).
        text_out = "".join(out)
        return {"value": text_out} if field["encode"] == "cell" else text_out

    def _typed_cell(self, value: Any, steps: list[str] | None, frames: list[dict[str, Any]]) -> Any:
        """A whole token in a cell keeps a number, a boolean, or a valid date DECLARED ``date``.

        ABSENT when the result is to be wrapped. A valid date cannot begin with
        "=", so nothing kept bare here can become a formula.
        """
        if is_number(value) or isinstance(value, bool):
            return value
        if not isinstance(value, str) or steps is None or parse_date(value) is None:
            return ABSENT
        found, decl = resolve_decl(steps, frames, self.variables)
        return value if found and isinstance(decl, dict) and decl.get("type") == "date" else ABSENT

    @staticmethod
    def _escaped_piece(piece: str, escape: Callable[[str], str], available: int) -> str:
        """Check the escaped size before allocating its expansion."""
        size = utf8_length(piece)
        if size > available:
            raise TemplateError("RENDER_TOO_LARGE", "")
        if escape in (escape_markdown, escape_html):
            for ch in piece:
                if escape is escape_html:
                    size += len(_HTML.get(ch, ch)) - 1
                else:
                    c = ord(ch)
                    size += int(33 <= c <= 47 or 58 <= c <= 64 or 91 <= c <= 96 or 123 <= c <= 126)
                if size > available:
                    raise TemplateError("RENDER_TOO_LARGE", "")
        return escape(piece)

    @staticmethod
    def _escaper(field: dict[str, Any], parent: dict[str, Any] | None) -> Callable[[str], str]:
        if field["encode"] == "markdown":
            return escape_markdown
        if field["encode"] == "markup":
            fmt = parent.get("format") if parent is not None else None
            if fmt == "markdown":
                return escape_markdown
            if fmt == "html":
                return escape_html
        return _identity

    def _count(self, value: Any) -> None:
        """One output value; a string also adds its bytes (SPEC.md section 10)."""
        self.nodes += 1
        if self.nodes > self.limits.output_nodes:
            raise TemplateError("RENDER_TOO_MANY_NODES", "")
        if isinstance(value, str):
            self.bytes += utf8_length(value)
            if self.bytes > self.limits.output_bytes:
                raise TemplateError("RENDER_TOO_LARGE", "")
