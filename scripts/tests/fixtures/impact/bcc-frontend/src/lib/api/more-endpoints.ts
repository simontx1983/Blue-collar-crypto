// Fixture for scripts/tests/impact-map.test.sh. Not real code.

import { bccFetchAsClient } from "@/lib/api/client";

/** The PATCH verb of an EDITABLE (POST, PUT, PATCH) registration. */
export function patchPrefs(): Promise<unknown> {
  return bccFetchAsClient("prefs", { method: "PATCH" });
}

/** A route registered with no methods argument. */
export function poke(): Promise<unknown> {
  return bccFetchAsClient("wild", { method: "PUT" });
}

/** Two routes fit; the one registered first serves it. */
export function getFileAb(): Promise<unknown> {
  return bccFetchAsClient("files/a/b");
}

/** 2^6 = 64 path alternatives: more than the evaluator keeps. */
export function getManyShapes(a: boolean, b: boolean, c: boolean, d: boolean, e: boolean, f: boolean): Promise<unknown> {
  return bccFetchAsClient(
    `many/${a ? "a1" : "a2"}/${b ? "b1" : "b2"}/${c ? "c1" : "c2"}/${d ? "d1" : "d2"}/${e ? "e1" : "e2"}/${f ? "f1" : "f2"}`,
  );
}
