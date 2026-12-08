import { readFileSync } from "node:fs";

it("reads a hop-3 module: not a candidate", () => {
  expect(readFileSync("src/components/TopFrame.tsx", "utf-8")).toContain("Listing");
});
