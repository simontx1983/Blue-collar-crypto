// Fixture for scripts/tests/impact-map.test.sh. Not real code.

const CMS = "https://cms.example.test";

/** A bare fetch() to /wp-json/<namespace>/: the namespace comes from the URL. */
export async function pingRaw(): Promise<unknown> {
  const response = await fetch(`${CMS}/wp-json/bcc/v1/ping-raw`, { method: "POST" });
  return response.json();
}
