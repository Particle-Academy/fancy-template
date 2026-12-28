import { describe, expect, it } from "vitest";
import { deepEquals, loadSuiteFrom } from "@particle-academy/fancy-conformance";
import { inspect, preview, render, TemplateError, validateData } from "../src/index";
import { runTemplateCase, type TemplateCase } from "./runner";
import inventory from "./fixtures/screens-inventory.json" with { type: "json" };

const environment = (globalThis as unknown as { process: { env: Record<string, string | undefined> } }).process.env;
const sibling = decodeURIComponent(new URL("../../fancy-conformance", import.meta.url).pathname).replace(/^\/(?=[A-Za-z]:\/)/, "");
const root = environment.FANCY_TEMPLATE_SCREENS_ROOT ?? sibling;
const rows = loadSuiteFrom(root, "template/screens").cases as unknown as TemplateCase[];

function kindLayout(value: unknown): unknown {
  if (Array.isArray(value)) return ["list", value.map(kindLayout)];
  if (value !== null && typeof value === "object") return ["object", Object.entries(value).map(([key, member]) => [key, kindLayout(member)])];
  return ["scalar"];
}

describe("the shared screens contract", () => {
  it("runs exactly the authored inventory, with no missing, extra or skipped row", () => {
    expect(inventory).toHaveLength(249);
    expect(rows.map((row) => row.id)).toEqual(inventory);
    expect(rows.filter((row) => row.skip && Object.keys(row.skip).length)).toEqual([]);
  });

  for (const row of rows) {
    it(row.id, () => {
      const actual = runTemplateCase(row);
      expect(deepEquals(actual, row.expected), JSON.stringify(actual)).toBe(true);
      expect(kindLayout(actual)).toEqual(kindLayout(row.expected));
    });
  }
});

describe("screen options belong to each call", () => {
  const template = { fancyTemplate: 1, writer: "fancy-screens", variables: { name: { type: "string" } }, document: { type: "heading", children: ["{{ name }}"] } };
  const options = { screenFields: { heading: [{ path: "children.*", encode: "text" as const }] } };

  it("does not cache an app's field permissions for the next call", () => {
    expect(render(template, { name: "Ada" }, options)).toEqual({ type: "heading", children: ["Ada"] });
    expect(() => render(template, { name: "Ada" })).toThrowError(expect.objectContaining({ code: "TOKEN_FORBIDDEN_FIELD" }));
  });

  it("renders with its own list after an earlier permissive inspect", () => {
    expect(inspect(template, options).ok).toBe(true);
    expect(() => render(template, { name: "Ada" })).toThrowError(expect.objectContaining({ code: "TOKEN_FORBIDDEN_FIELD" }));
  });

  it("writes positive zero for both data and literal value fields", () => {
    const t = { fancyTemplate: 1, writer: "fancy-screens", variables: { n: { type: "number" } },
      document: { type: "table", props: { rows: [["{{ n }}", -0]] } } };
    const doc = render(t, { n: -0 }, { screenFields: { table: [{ path: "props.rows.*.*", encode: "value" }] } });
    const values = ((doc.props as { rows: number[][] }).rows[0])!;
    expect(values.every((value) => Object.is(value, 0))).toBe(true);
  });

  for (const [name, call] of Object.entries({
    inspect: (o: unknown) => inspect(template, o as Parameters<typeof inspect>[1]),
    validateData: (o: unknown) => validateData(template, { name: "Ada" }, o as Parameters<typeof validateData>[2]),
    preview: (o: unknown) => preview(template, o as Parameters<typeof preview>[1]),
    render: (o: unknown) => render(template, { name: "Ada" }, o as Parameters<typeof render>[2]),
  })) {
    it(`${name} reads and refuses an unsafe option list`, () => {
      const unsafe = { screenFields: { heading: [{ path: "props.href", encode: "text" }] } };
      expect(() => call(unsafe)).toThrowError(TemplateError);
      expect(() => call(unsafe)).toThrowError(expect.objectContaining({ code: "OPTION_FIELDS", path: "/screenFields/heading/0/path" }));
    });
  }
});
