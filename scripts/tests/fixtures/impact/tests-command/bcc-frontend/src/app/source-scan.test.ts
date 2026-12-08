import { readFileSync } from "node:fs";

it("the list has no inline colour", () => {
  expect(readFileSync("src/components/TopList.tsx", "utf-8")).not.toMatch(/#[0-9a-f]{6}/);
});
