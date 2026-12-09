// hop 1: imports the client by the @/ alias
import { getTop } from "@/lib/api/top-endpoints";

export function useTop(): Promise<unknown> {
  return getTop();
}

export type TopRow = { id: number };

export interface TopShape { id: number }
