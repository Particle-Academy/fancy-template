"""Authored screens rows, consumed independently from SPEC.md 9.1."""

from __future__ import annotations

import json
import math
import os
from pathlib import Path
from typing import Any

import pytest
from fancy_conformance import cases, equals

from fancy_template import TemplateError, inspect, preview, render, validate_data
from template_runner import run_template_case

REPO = Path(__file__).resolve().parents[2]
FIXTURES = Path(os.environ.get("FANCY_TEMPLATE_SCREENS_ROOT", REPO.parent / "fancy-conformance"))
ROWS = cases("template/screens", root=FIXTURES)


def _kind_layout(value: Any) -> Any:
    if isinstance(value, list):
        return ["list", [_kind_layout(member) for member in value]]
    if isinstance(value, dict):
        return ["object", [[key, _kind_layout(member)] for key, member in value.items()]]
    return ["scalar"]


def test_screens_inventory_is_exact_and_has_no_skips() -> None:
    inventory = json.loads((REPO / "tests/fixtures/screens-inventory.json").read_text())
    assert len(inventory) == 223
    assert [row["id"] for row in ROWS] == inventory
    assert not any(row.get("skip") for row in ROWS)


@pytest.mark.parametrize("row", ROWS, ids=[row["id"] for row in ROWS])
def test_screens_row(row: dict[str, Any]) -> None:
    actual = run_template_case(row)
    assert equals(actual, row["expected"]), actual
    assert _kind_layout(actual) == _kind_layout(row["expected"])


def test_screen_permissions_are_not_cached_between_calls() -> None:
    template = {
        "fancyTemplate": 1,
        "writer": "fancy-screens",
        "variables": {"name": {"type": "string"}},
        "document": {"type": "heading", "children": ["{{ name }}"]},
    }
    options = {"screenFields": {"heading": [{"path": "children.*", "encode": "text"}]}}
    assert render(template, {"name": "Ada"}, options) == {"type": "heading", "children": ["Ada"]}
    with pytest.raises(TemplateError) as caught:
        render(template, {"name": "Ada"})
    assert caught.value.code == "TOKEN_FORBIDDEN_FIELD"


@pytest.mark.parametrize("operation", ["inspect", "validateData", "preview", "render"])
def test_every_screens_api_refuses_unsafe_options(operation: str) -> None:
    template = {"fancyTemplate": 1, "writer": "fancy-screens", "document": {"type": "heading"}}
    options = {"screenFields": {"heading": [{"path": "props.href", "encode": "text"}]}}
    calls = {
        "inspect": lambda: inspect(template, options),
        "validateData": lambda: validate_data(template, {}, options),
        "preview": lambda: preview(template, options),
        "render": lambda: render(template, {}, options),
    }
    with pytest.raises(TemplateError) as caught:
        calls[operation]()
    assert caught.value.code == "OPTION_FIELDS"
    assert caught.value.path == "/screenFields/heading/0/path"


def test_render_uses_its_own_list_after_an_earlier_permissive_inspect() -> None:
    template = {
        "fancyTemplate": 1,
        "writer": "fancy-screens",
        "variables": {"name": {"type": "string"}},
        "document": {"type": "heading", "children": ["{{ name }}"]},
    }
    assert inspect(template, {"screenFields": {"heading": [{"path": "children.*", "encode": "text"}]}})["ok"]
    with pytest.raises(TemplateError) as caught:
        render(template, {"name": "Ada"})
    assert caught.value.code == "TOKEN_FORBIDDEN_FIELD"


def test_value_zero_has_a_positive_sign_for_data_and_literals() -> None:
    template = {
        "fancyTemplate": 1,
        "writer": "fancy-screens",
        "variables": {"n": {"type": "number"}},
        "document": {"type": "table", "props": {"rows": [["{{ n }}", -0.0]]}},
    }
    document = render(
        template, {"n": -0.0}, {"screenFields": {"table": [{"path": "props.rows.*.*", "encode": "value"}]}}
    )
    assert all(math.copysign(1.0, value) > 0 for value in document["props"]["rows"][0])


@pytest.mark.parametrize("number", [2**53 - 1, 2**53, -(2**53)])
def test_real_integer_magnitude_boundary(number: int) -> None:
    assert type(number) is int
    template = {
        "fancyTemplate": 1,
        "writer": "fancy-screens",
        "variables": {"n": {"type": "number"}},
        "document": {"type": "table", "props": {"rows": [["{{ n }}"]]}},
    }
    options = {"screenFields": {"table": [{"path": "props.rows.*.*", "encode": "value"}]}}
    if number == 2**53 - 1:
        assert render(template, {"n": number}, options)["props"]["rows"][0][0] == number
    else:
        with pytest.raises(TemplateError) as caught:
            render(template, {"n": number}, options)
        assert caught.value.code == "VALUE_UNSAFE_NUMBER"
        assert caught.value.path == "/document/props/rows/0/0"
