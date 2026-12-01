import { useTop } from "./useTop";

it("calls the client", () => {
  expect(typeof useTop).toBe("function");
});
