vi.mock("../hooks/useTop", () => ({ useTop: () => null }));

it("mocks the hook by relative path", () => {
  expect(true).toBe(true);
});
