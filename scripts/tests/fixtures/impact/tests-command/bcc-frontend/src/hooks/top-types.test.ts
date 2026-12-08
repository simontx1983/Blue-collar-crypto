import type { TopRow } from "./useTop";

it("only uses the type", () => {
  const row: TopRow = { id: 1 };
  expect(row.id).toBe(1);
});
