import { useUnrelated } from "./useUnrelated";

it("is about another export of the same module", () => {
  expect(typeof useUnrelated).toBe("function");
});
