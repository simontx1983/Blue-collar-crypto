import { readFileSync } from "node:fs";

it("the listing has no inline colour", () => {
  expect(readFileSync("src/components/listing.tsx", "utf-8")).not.toMatch(/#[0-9a-f]{6}/);
});
