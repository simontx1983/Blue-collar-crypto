// Fixture for scripts/tests/impact-map.test.sh. Not real code.

import { bccFetchAsClient } from "@/lib/api/client";
import { bccTrustFetch } from "@/lib/api/bcc-trust-client";

// Paths built from module-level constants and module helpers.
const GADGETS = "gadgets";
const ITEMS_PATH = `${GADGETS}/items`;
const gadgetPath = (suffix: string) => `${GADGETS}/${suffix}`;

function query(limit?: number): string {
  const qs = limit !== undefined ? `limit=${limit}` : "";
  return qs !== "" ? `?${qs}` : "";
}

export function listGadgetItems(limit?: number): Promise<unknown> {
  return bccFetchAsClient(`${ITEMS_PATH}${query(limit)}`);
}

/** The route only accepts GET. */
export function deleteGadgetItems(): Promise<unknown> {
  return bccFetchAsClient(gadgetPath("items"), { method: "DELETE" });
}

/** bcc-trust/v1, through its own helper. */
export function endorse(): Promise<unknown> {
  return bccTrustFetch("/endorse", { method: "POST" });
}

/** Built only from a parameter: no literal segment to match. */
export function fetchAnything(path: string): Promise<unknown> {
  return bccFetchAsClient(path);
}

/** A route registered with class constants. */
export function getFx(slug: string): Promise<unknown> {
  const path = `fx/${slug}`;
  return bccFetchAsClient(path, { method: "GET" });
}
