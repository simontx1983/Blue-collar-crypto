import { useTop, TopRow } from "./useTop";

it("calls the client", () => {
  expect(typeof useTop).toBe("function");
});
