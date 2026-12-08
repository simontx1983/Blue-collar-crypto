import { TopShape } from "./useTop";

it("names only an interface, without import type", () => {
  const s: TopShape = { id: 1 };
  expect(s.id).toBe(1);
});
