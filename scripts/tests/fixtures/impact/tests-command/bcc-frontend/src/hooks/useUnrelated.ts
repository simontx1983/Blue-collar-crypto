// imports the same module, but not the reached symbol: not a hop
import { getUnrelated } from "@/lib/api/top-endpoints";

export function useUnrelated(): Promise<unknown> {
  return getUnrelated();
}
