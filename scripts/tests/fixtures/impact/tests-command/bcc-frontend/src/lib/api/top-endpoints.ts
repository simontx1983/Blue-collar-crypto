import { bccFetchAsClient } from "@/lib/api/client";

export function getTop(): Promise<unknown> {
  return bccFetchAsClient("fx-top");
}

export function getUnrelated(): Promise<unknown> {
  return bccFetchAsClient("fx-unrelated");
}
