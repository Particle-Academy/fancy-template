# fancy-template

Document templates for the Fancy document writers -- fine-print (PDF), last-word
(docx), dark-slide (pptx), holy-sheet (xlsx), and fancy-screens schema trees. A template is a writer document
with `{{ tokens }}` in some string values and JSON directives on some array
items, plus a declaration of the data it needs:

```json
{ "fancyTemplate": 1, "writer": "fine-print",
  "variables": { "recipientName": { "type": "string", "required": true, "maxLength": 200 } },
  "document": { "blocks": [ { "type": "paragraph", "runs": [ { "text": "{{ recipientName }}" } ] } ] } }
```

One specification (`SPEC.md`), three implementations with the same API:

```php
use FancyTemplate\Template;                       // composer require particle-academy/fancy-template

Template::inspect($template);                      // at SAVE time: ['ok' => bool, 'issues' => [...]]
Template::validateData($template, $data);          // before render
$doc = Template::render($template, $data);         // plain writer JSON, or throws TemplateError
$pdf = \FinePrint\Agent::toBytes($doc);            // the writer validates it again
```

```ts
import { inspect, validateData, render } from "@particle-academy/fancy-template";
const doc = render(template, data);                // throws TemplateError { code, path, variable }
```

```python
from fancy_template import inspect, validate_data, render
doc = render(template, data)                       # raises TemplateError
```

Missing data is loud, errors carry a code and a JSON Pointer and never a data
value, and every input is bounded. Values are encoded for where they land:
holy-sheet strings are written `{ "value": s }` so data can never become a
formula; dark-slide values are escaped for the element's markdown or html.

The configurable `limits.outputBytes` budget (8 MiB by default) counts UTF-8
string bytes across the output. It is enforced while each field, escaped value
and joined value is built; an oversized result raises `RENDER_TOO_LARGE` without
returning a partial document. Set it in the existing options object in any of
the three languages.

The three legs run the same 249 existing `template/*` conformance rows and the
249 new `template/screens` rows, and produce byte-identical output on every row and on
the realistic templates in `examples/` (`php php/tests/parity.php`).

<!-- fancy-agents-note:start -->
> **For agents.** This package is listed on the Fancy MCP catalog server at
> `https://ui.particle.academy/mcp` (streamable HTTP, no API key; MCP id `fancy-ui`),
> with install commands and docs, alongside the rest of the kit. How an agent
> installs and uses this package is in [AGENTS.md](https://github.com/Particle-Academy/fancy-template/blob/main/AGENTS.md).
<!-- fancy-agents-note:end -->

## A fancy-screens schema as the template

The writer returns a plain `{ id?, type, props?, children? }` schema tree;
nothing is drawn and fancy-screens is not a dependency. The app supplies the
fields it allows, in options rather than in the stored template:

```ts
const template = {
  fancyTemplate: 1, writer: "fancy-screens",
  variables: {
    name: { type: "string" },
    rate: { type: "number" },
    missingRate: { type: "number" },
  },
  document: { type: "panel", children: [
    { type: "heading", children: ["Hello {{ name }}"] },
    { type: "echart", props: { option: { series: [
      { type: "bar", data: ["{{ rate }}", '{{ missingRate | default:"-" }}'] },
    ] } } },
  ] },
};
const options = { screenFields: {
  heading: [{ path: "children.*", encode: "text" as const }],
  echart: [{ path: "props.option.series.*.data.*", encode: "value" as const }],
} };
const schema = render(template, { name: "Ada", rate: 0 }, options);
// The chart data is [0, "-"], never a made-up zero for an absent measurement.
```

PHP and Python use the same `screenFields` keys. Pass the same options to
`inspect`, `validateData` / `validate_data`, `preview` and `render`. A field list
inside the envelope is refused, and every render applies its own list. No list
means no tokens. Other writers ignore this option, including malformed lists.

- Paths begin at the component node. `*` is one key or index; `**` is invalid.
  A nested node uses its own type's list. ECharts series are props data, not
  schema nodes. Rule order is significant: the first matching rule wins.
- `text` preserves filled values as text. `markdown` escapes filled values;
  the app must use react-fancy **6.33.2 or later** for safe markdown rendering.
- `value` preserves whole-token numbers, booleans and strings. `"1062.4900"`
  stays a string. Text around a token makes a string; containers are refused.
  Magnitudes above `9007199254740991` are refused: send a string. Numeric zero,
  including `-0.0`, becomes positive zero. `null` remains a data type error.
- `value` cannot select schema `children`. Node ids and types cannot contain
  tokens. `$each`, `$value` and `$spread` work normally, but literal ids on
  repeated schema nodes (including descendants and spread groups) are refused.
  Keep ids only on non-repeated nodes; props data columns named id/type remain
  usable.
- Unsafe keys are refused at every depth, even behind a wildcard or directive:
  `formatter`, `valueFormatter`, `link`, `sublink`, `href`, `xlinkHref`,
  `xlink:href`, `src`, `srcSet`, `srcDoc`, `action`, `formAction`, `poster`,
  `html`, `innerHTML`, `dangerouslySetInnerHTML`, `style`, `extraCssText`, and
  `on` followed by an uppercase letter. Fixed names ignore ASCII case.
  `TOKEN_UNSAFE_FIELD` names the template location: rename that column.
- `url`, `online_orders` and `onset` are ordinary keys. An app must not list
  `url` for a component that opens it, or list another image-source, styling or
  executable prop. The app's list is a trust decision, not a sanitizer.

Screens uses JavaScript-compatible map order: canonical indexes from `"0"`
to `"4294967294"` sort numerically before ordinary keys in input order. Empty
literal objects and lists keep their kinds. In declared object contexts, an
empty list is read as an empty object: this includes the bound data root,
object variables/properties and their defaults/examples. `variables: []` and
`properties: []` are also empty maps. Non-empty lists there remain invalid;
empty objects are never read as lists. Non-empty objects with exactly the keys
`"0"` through `"n-1"` are refused with `TEMPLATE_OBJECT_KEYS` where they would
be written. Rename those keys or send a real list. In PHP, decode JSON as
objects (`json_decode($json)`, without `true`), or use Laravel's `object` cast.
An array cast or associative JSON decode has already erased empty object/list
and numbered-object identity. Use `stdClass` / `(object) []` when building an
object by hand. Literal PHP lists in the document stay lists. `render()`
normally returns a PHP array for a non-empty root object, or `stdClass` for an
empty root object. Empty objects inside the result are `stdClass`; JSON lists
are PHP arrays. Pass that tree to `json_encode()` without recursively casting
its objects to arrays. Existing writers keep their bytes and validation behavior.

For ECharts categories, list `props.option.xAxis.data.*` as `value`. For pie
objects also list `props.option.series.*.data.*.name` and
`props.option.series.*.data.*.value`. The `"-"` sentinel above is for ECharts;
react-fancy's own charts before 6.36.0 turn it into NaN. From 6.36.0, such text
is a missing value drawn as a gap, with a development warning. `null` is still
cleaner, so a wrapper can map the sentinel to `null`. Full rules and error
pointers: SPEC.md section 9.1.

## A customer's own file as the template

Any `.docx` / `.dotx`, `.pptx` / `.potx` / `.ppsx` or `.xlsx` / `.xltx` with
`{{ tokens }}` typed into it can be filled as it is (PHP; SPEC.md section 12):

```php
$found = Template::inspectFile($bytes);            // ['ok', 'format', 'kind', 'issues', 'placeholders', 'variables']
// placeholders: [['path' => '/word/document.xml#p1', 'token' => '{{ client }}', 'variable' => 'client'], ...]

$filled = Template::renderFile($bytes, ['client' => 'Ada & Co'], [
    'variables' => ['client' => ['type' => 'string', 'required' => true]],   // optional; without it names are inferred
]);
```

- Each token is replaced in the file's own text, including one Word has split
  across runs: the value goes into the run holding `{{` and takes its
  formatting; the rest of the token is cut from the runs after it; no run is
  removed.
- Every member without a token is copied as its original zip record, byte for
  byte. Values are XML-escaped; an xlsx value is always text, never a formula.
- Read and filled: docx body, tables, text boxes, headers, footers, footnotes,
  endnotes, comments; pptx slides, layouts, masters, notes; xlsx shared and
  inline strings. A token anywhere else is refused, not left behind.
- Refused with a typed `FILE_` code: a DOCTYPE in any part read, zip bombs,
  size and entry caps, traversal or duplicate entry names, macro-enabled and
  encrypted files. Nothing a file points at is ever fetched.

The TypeScript and Python legs throw `FileTemplatesNotImplementedError` for now.
Repeating sections (a row per line item) are not covered yet.

`examples/` holds the default certificate (fine-print), an invoice (last-word),
a quarterly deck (dark-slide) and a regional report (holy-sheet).

**Status:** all three legs are published on Packagist, npm and PyPI. Office-file
templates are currently PHP-only. See `CHANGELOG.md` for release history.
