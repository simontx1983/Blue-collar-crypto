vi.mock("@/components/TopList", () => ({ default: () => null }));

it("mocks a hop-2 module: an indirect candidate", () => {
  expect(true).toBe(true);
});
