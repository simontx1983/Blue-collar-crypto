import TopList from "./TopList";

it("imports a hop-2 module: an indirect candidate at hop 3", () => {
  expect(typeof TopList).toBe("function");
});
