// Fixture: the fetch helper. Not real code.
export async function bccFetchAsClient<T>(path: string, options: { method?: string } = {}): Promise<T> {
  const response = await fetch(`https://cms.example.test/wp-json/bcc/v1/${path}`, options);
  return (await response.json()) as T;
}
