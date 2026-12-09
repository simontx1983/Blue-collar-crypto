// Fixture: test files are never scanned. If they were, this function
// would appear as an unmatched client call in the impact map tests.

import { bccFetchAsClient } from "@/lib/api/client";

export function shouldNotBeScanned(): Promise<unknown> {
  return bccFetchAsClient("never/scanned");
}
