import { bccFetchAsClient } from "@/lib/api/client";

export function getPanel(): Promise<unknown> {
  return bccFetchAsClient("fx-panel");
}
