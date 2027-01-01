from typing import Any

import pytest

from fancy_template import TemplateError, _renderer, render
from fancy_template._filters import apply_filter


def template(text: str, fmt: str | None = None) -> dict[str, Any]:
    if fmt:
        return {
            "fancyTemplate": 1,
            "writer": "dark-slide",
            "variables": {"x": {"type": "string"}},
            "document": {"slides": [{"elements": [{"type": "text", "format": fmt, "content": text}]}]},
        }
    return {
        "fancyTemplate": 1,
        "writer": "fine-print",
        "variables": {"x": {"type": "string"}},
        "document": {"blocks": [{"type": "paragraph", "runs": [{**({"format": fmt} if fmt else {}), "text": text}]}]},
    }


@pytest.mark.parametrize(("fmt", "value", "calls"), [(None, "é", 3), ("markdown", "[", 3), ("html", "&", 2)])
def test_stops_work_within_field_at_escaped_byte_budget(
    monkeypatch: pytest.MonkeyPatch, fmt: str | None, value: str, calls: int
) -> None:
    seen = []
    real = _renderer.apply_filter

    def counted(*args: Any, **kwargs: Any) -> Any:
        seen.append(1)
        return real(*args, **kwargs)

    monkeypatch.setattr(_renderer, "apply_filter", counted)
    with pytest.raises(TemplateError) as failure:
        render(
            template("{{x|upper}}.{{x|upper}}.{{x|upper}}.{{x|upper}}", fmt),
            {"x": value},
            {"limits": {"outputBytes": (4 + len(fmt) if fmt else 9) + 6}},
        )
    assert failure.value.code == "RENDER_TOO_LARGE"
    assert failure.value.path == ""
    assert len(seen) == calls


def test_bounds_join_before_constructing_output() -> None:
    with pytest.raises(TemplateError) as failure:
        apply_filter({"name": "join", "arg": "é"}, ["é", "é"], 5)
    assert failure.value.code == "RENDER_TOO_LARGE"
    assert apply_filter({"name": "join", "arg": "é"}, ["é", "é"], 6) == "ééé"


def test_passes_remaining_budget_through_filters() -> None:
    value = template('{{xs|join:" / "}}{{y}}')
    value["variables"] = {"xs": {"type": "array", "items": {"type": "string"}}, "y": {"type": "string"}}
    with pytest.raises(TemplateError) as failure:
        render(value, {"xs": ["aa", "bb", "cc"]}, {"limits": {"outputBytes": 15}})
    assert failure.value.code == "RENDER_TOO_LARGE"
    assert failure.value.path == ""


def test_keeps_utf8_boundaries_and_accepted_output() -> None:
    value = template("{{x}}.{{x}}")
    assert render(value, {"x": "é"}, {"limits": {"outputBytes": 14}}) == {
        "blocks": [{"type": "paragraph", "runs": [{"text": "é.é"}]}]
    }
    with pytest.raises(TemplateError):
        render(value, {"x": "é"}, {"limits": {"outputBytes": 13}})
