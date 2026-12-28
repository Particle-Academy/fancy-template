import type { Options, ScreenFields } from "../src/index";

// Both documented empty rule forms must be expressible through the public API.
export const emptyRuleForms: ScreenFields = { heading: {}, table: [] };
export const emptyRuleOptions: Options = { screenFields: emptyRuleForms };

// @ts-expect-error The empty-map form must not admit arbitrary nonempty rules.
export const unknownRuleKey: ScreenFields = { heading: { unexpected: true } };
// @ts-expect-error Only text, markdown and value are field encodings.
export const unknownEncoding: ScreenFields = { heading: [{ path: "children.*", encode: "html" }] };
