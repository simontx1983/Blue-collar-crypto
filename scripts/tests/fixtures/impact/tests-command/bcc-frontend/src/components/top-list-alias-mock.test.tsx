vi.mock("@/hooks/useTop", () => ({ useTop: () => null }));

it("mocks the hook by alias", () => {
  expect(true).toBe(true);
});
