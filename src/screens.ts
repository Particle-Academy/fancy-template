/** App-owned screen field rules and template-path policy, SPEC.md 9.1. */
import { TemplateError } from "./errors";
import { isObject, own, plain, pointer, setOwn, type Json, type JsonObject } from "./json";
import type { Options } from "./limits";
import type { FieldRule } from "./profile";

export interface ScreenField {
  path: string;
  encode: "text" | "markdown" | "value";
}
export type ScreenFields = Record<string, readonly ScreenField[] | Readonly<Record<string, never>>>;
export type ScreenRules = Map<string, (FieldRule & { pattern: string[] })[]>;

/** Screens map order and JSON kinds, applied only at the new writer's boundary. */
export function screenOrder<T>(value: T): T {
  const shell = (item: unknown): unknown => {
    if (Array.isArray(item)) return [];
    if (isObject(item)) return {};
    return item;
  };
  const result = shell(value);
  const pending: [unknown, unknown][] = [[value, result]];
  while (pending.length > 0) {
    const [source, target] = pending.pop()!;
    if (!Array.isArray(source) && !isObject(source)) continue;
    const entries = Object.entries(source);
    for (const [key, member] of entries) {
      const next = shell(member);
      setOwn(target as Record<string, unknown>, key, next);
      if (member !== null && typeof member === "object") pending.push([member, next]);
    }
  }
  return result as T;
}

export function screenTemplate(template: unknown): ReturnType<typeof plain> {
  const result = plain(template);
  if (result[0] && isObject(result[1]) && own(result[1], "writer") === "fancy-screens") return [true, screenDeclarations(screenOrder(result[1]))];
  return result;
}

function emptyObjectAlias(value: Json): Json {
  return Array.isArray(value) && value.length === 0 ? {} : value;
}

/** Read only object-declared empty lists as objects, never literal document lists. */
export function screenValue(value: Json, declaration: Json): Json {
  const box: { value: Json } = { value };
  type Job = { value: Json; declaration: Json; parent: JsonObject | Json[]; key: string };
  const pending: Job[] = [{ value, declaration, parent: box, key: "value" }];
  while (pending.length > 0) {
    const job = pending.pop()!;
    const decl = job.declaration;
    if (!isObject(decl)) continue;
    if (own(decl, "type") === "object") {
      const object = emptyObjectAlias(job.value);
      setOwn(job.parent as Record<string, unknown>, job.key, object);
      const properties = own(decl, "properties");
      if (isObject(object) && isObject(properties)) {
        for (const [name, child] of Object.entries(properties)) {
          if (Object.hasOwn(object, name)) pending.push({ value: own(object, name) as Json, declaration: child, parent: object, key: name });
        }
      }
    } else if (own(decl, "type") === "array" && Array.isArray(job.value)) {
      const items = own(decl, "items");
      if (isObject(items)) job.value.forEach((member, index) => pending.push({ value: member, declaration: items, parent: job.value as Json[], key: String(index) }));
    }
  }
  return box.value;
}

function screenDeclarations(template: JsonObject): JsonObject {
  if (Object.hasOwn(template, "variables")) setOwn(template, "variables", emptyObjectAlias(own(template, "variables") as Json));
  const variables = own(template, "variables");
  const pending: Json[] = isObject(variables) ? Object.values(variables) : [];
  while (pending.length > 0) {
    const decl = pending.pop()!;
    if (!isObject(decl)) continue;
    if (own(decl, "type") === "object" && Object.hasOwn(decl, "properties")) {
      setOwn(decl, "properties", emptyObjectAlias(own(decl, "properties") as Json));
      const properties = own(decl, "properties");
      if (isObject(properties)) for (const child of Object.values(properties)) pending.push(child);
    } else if (own(decl, "type") === "array" && isObject(own(decl, "items"))) pending.push(own(decl, "items") as Json);
    for (const key of ["default", "example"]) {
      if (Object.hasOwn(decl, key)) setOwn(decl, key, screenValue(own(decl, key) as Json, decl));
    }
  }
  return template;
}

export function screenData(value: Json, template: Json): Json {
  const variables = isObject(template) ? own(template, "variables") : null;
  return screenValue(value, { type: "object", properties: isObject(variables) ? variables : {} });
}

export function ambiguousScreenObject(value: unknown): boolean {
  if (!isObject(value)) return false;
  const keys = Object.keys(value);
  return keys.length > 0 && keys.every((key, index) => key === String(index));
}

const UNSAFE = new Set([
  "formatter", "valueformatter", "link", "sublink", "href", "xlinkhref", "xlink:href",
  "src", "srcset", "srcdoc", "action", "formaction", "poster", "html", "innerhtml",
  "dangerouslysetinnerhtml", "style", "extracsstext",
]);

function unsafeKey(key: string): boolean {
  return UNSAFE.has(key.replace(/[A-Z]/g, (ch) => ch.toLowerCase())) || /^on[A-Z]/.test(key);
}

function invalid(path: string): never {
  throw new TemplateError("OPTION_FIELDS", path);
}

/** Other writers never read this option; new maps are normalized per call. */
export function screenRules(template: Json | null, options: Options | undefined): ScreenRules | undefined {
  if (!isObject(template) || own(template, "writer") !== "fancy-screens") return undefined;
  const given: unknown = options?.screenFields;
  const out: ScreenRules = new Map();
  if (given === undefined || (Array.isArray(given) && given.length === 0)) return out;
  if (!isObject(given)) invalid("/screenFields");
  for (const component of Object.keys(given)) {
    if (component.length === 0 || /^[0-9]+$/.test(component)) invalid("/screenFields");
  }
  for (const [component, input] of Object.entries(given)) {
    const at = pointer("/screenFields", component);
    const rules: unknown = isObject(input) && Object.keys(input).length === 0 ? [] : input;
    if (!Array.isArray(rules)) invalid(at);
    const fields: (FieldRule & { pattern: string[] })[] = [];
    for (const [index, rule] of rules.entries()) {
      const base = pointer(at, index);
      if (!isObject(rule)) invalid(base);
      const path = own(rule, "path");
      if (typeof path !== "string" || path.length === 0) invalid(pointer(base, "path"));
      const pattern = path.split(".");
      if (pattern.some((key) => key.length === 0 || key === "**" || unsafeKey(key))) invalid(pointer(base, "path"));
      const encode = own(rule, "encode");
      if (encode !== "text" && encode !== "markdown" && encode !== "value") invalid(pointer(base, "encode"));
      if (encode === "value" && (pattern[0] === "children" || pattern[0] === "*")) invalid(pointer(base, "encode"));
      for (const key of Object.keys(rule)) if (key !== "path" && key !== "encode") invalid(pointer(base, key));
      fields.push({ path, encode, pattern });
    }
    out.set(component, fields);
  }
  return out;
}

/** The new encoding alone canonicalizes zero and refuses unsafe numbers. */
export function screenNumber(value: number, path: string): number {
  if (Math.abs(value) > 9007199254740991) throw new TemplateError("VALUE_UNSAFE_NUMBER", path);
  return value === 0 ? 0 : value;
}

interface Entry {
  field: FieldRule | null;
  unsafe: boolean;
}

/**
 * Index physical template pointers while resolving directive positions. A loop
 * renders the same pointer repeatedly; no expanded data or document is indexed.
 * Only schema children introduce a node scope, never props data's `type` key.
 */
export class Screens {
  private readonly entries = new Map<string, Entry>();
  private readonly duplicates = new Set<string>();

  constructor(private readonly rules: ScreenRules, document: Json) {
    this.walk(document, "/document", [], null, true, false, false, false, false);
  }

  field(path: string): FieldRule | null { return this.entries.get(path)?.field ?? null; }
  tokenError(path: string): string { return this.entries.get(path)?.unsafe ? "TOKEN_UNSAFE_FIELD" : "TOKEN_FORBIDDEN_FIELD"; }
  issue(path: string): string | null { return this.duplicates.has(path) ? "DIRECTIVE_DUPLICATE_ID" : null; }

  private walk(value: Json, path: string, relative: string[], component: string | null, node: boolean,
    repeated: boolean, unsafe: boolean, structural: boolean, element: boolean): void {
    if (Array.isArray(value)) {
      const childNode = relative.length === 1 && relative[0] === "children";
      value.forEach((item, index) => this.walk(item, pointer(path, index), [...relative, String(index)], component,
        childNode, repeated, unsafe, structural, true));
      return;
    }
    if (isObject(value)) {
      repeated ||= element && Object.hasOwn(value, "$each");
      if (element && Object.hasOwn(value, "$value")) {
        const content = own(value, "$value") as Json;
        const at = pointer(path, "$value");
        if (own(value, "$spread") === true && Array.isArray(content)) {
          content.forEach((member, index) => this.walk(member, pointer(at, index), relative, component,
            node, true, unsafe, structural, true));
        } else {
          this.walk(content, at, relative, component, node, repeated, unsafe, structural, false);
        }
        return;
      }
      if (node) {
        const type = own(value, "type");
        component = typeof type === "string" ? type : null;
        relative = [];
        if (repeated && Object.hasOwn(value, "id")) {
          const id = own(value, "id");
          if (typeof id !== "string" || !id.includes("{{")) this.duplicates.add(pointer(path, "id"));
        }
      }
      for (const [key, member] of Object.entries(value)) {
        if (key.startsWith("$")) continue;
        this.walk(member, pointer(path, key), [...relative, key], component, false, repeated,
          unsafe || unsafeKey(key), structural || (node && (key === "id" || key === "type")), false);
      }
      return;
    }
    let field: FieldRule | null = null;
    if (!unsafe && !structural && component !== null) {
      for (const candidate of this.rules.get(component) ?? []) {
        if (candidate.pattern.length === relative.length && candidate.pattern.every((key, index) => key === "*" || key === relative[index])) {
          field = candidate;
          break;
        }
      }
    }
    this.entries.set(path, { field, unsafe });
  }
}
