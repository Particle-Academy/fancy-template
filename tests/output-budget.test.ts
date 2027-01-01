import { expect, it, vi } from "vitest";
import { render, TemplateError } from "../src/index";
import * as filters from "../src/filters";

const template = (text: string, format?: string) => ({
  fancyTemplate: 1, writer: "fine-print", variables: { x: { type: "string" } },
  document: { blocks: [{ type: "paragraph", runs: [{ text }] }] },
  ...(format ? { writer: "dark-slide", document: { slides: [{ elements: [{ type: "text", format, content: text }] }] } } : {}),
});

for (const [format, value, calls] of [[undefined, "é", 3], ["markdown", "[", 3], ["html", "&", 2]] as const) {
  it(`stops work within a field at the escaped byte budget: ${format ?? "plain"}`, () => {
    const spy = vi.spyOn(filters, "applyFilter");
    try {
      expect(() => render(template("{{x|upper}}.{{x|upper}}.{{x|upper}}.{{x|upper}}", format), { x: value }, { limits: { outputBytes: (format ? 4 + format.length : 9) + 6 } })).toThrowError(expect.objectContaining({ code: "RENDER_TOO_LARGE", path: "" }));
      expect(spy).toHaveBeenCalledTimes(calls);
    } finally { spy.mockRestore(); }
  });
}

it("bounds a join before it constructs the resulting string", () => {
  expect(() => filters.applyFilter({ name: "join", arg: "é" }, ["é", "é"], 5)).toThrowError(expect.objectContaining({ code: "RENDER_TOO_LARGE" }));
  expect(filters.applyFilter({ name: "join", arg: "é" }, ["é", "é"], 6)).toBe("ééé");
});

it("passes the remaining output budget through filters", () => {
  const t = template('{{xs|join:" / "}}{{y}}');
  t.variables = { xs: { type: "array", items: { type: "string" } }, y: { type: "string" } } as never;
  expect(() => render(t, { xs: ["aa", "bb", "cc"] }, { limits: { outputBytes: 15 } })).toThrowError(expect.objectContaining({ code: "RENDER_TOO_LARGE", path: "" }));
});

it("keeps exact UTF-8 boundaries and accepted output unchanged", () => {
  const t = template("{{x}}.{{x}}");
  expect(render(t, { x: "é" }, { limits: { outputBytes: 14 } })).toEqual({ blocks: [{ type: "paragraph", runs: [{ text: "é.é" }] }] });
  expect(() => render(t, { x: "é" }, { limits: { outputBytes: 13 } })).toThrow(TemplateError);
});
