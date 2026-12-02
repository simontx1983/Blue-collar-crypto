// Fixture for scripts/tests/impact-map.test.sh. Not real code.
// A fetch helper's own body is not a client call.

const BASE = "https://cms.example.test";

export async function bccFetchAsClient<T>(
  path: string,
  options: { method?: string } = {},
): Promise<T> {
  const response = await fetch(`${BASE}/wp-json/bcc/v1/${path}`, options);
  return (await response.json()) as T;
}
