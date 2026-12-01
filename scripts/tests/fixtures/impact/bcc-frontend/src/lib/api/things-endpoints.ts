// Fixture for scripts/tests/impact-map.test.sh. Not real code.

import { bccFetchAsClient } from "@/lib/api/client";

/** A literal segment beats a parameter: things/search, never things/{id}. */
export function getThingSearch(q: string): Promise<unknown> {
  return bccFetchAsClient<unknown>(`things/search?q=${encodeURIComponent(q)}`, { method: "GET" });
}

/** A placeholder prefers the parameter route over the literal one. */
export function getThing(id: string): Promise<unknown> {
  return bccFetchAsClient(`things/${encodeURIComponent(id)}`);
}

export function getPopularWidgets(signal?: AbortSignal): Promise<unknown> {
  return bccFetchAsClient(
    "widgets/popular",
    signal !== undefined ? { method: "GET", signal } : { method: "GET" },
  );
}

export const getWidget = async (id: number): Promise<unknown> =>
  bccFetchAsClient(`widgets/${id}`, { method: "GET" });
