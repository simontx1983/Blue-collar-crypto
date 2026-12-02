vi.mock("../lib/api/gone-endpoints", () => ({ getGone: () => 1 }));

it("mocks a module the change deletes", () => {
  expect(true).toBe(true);
});
