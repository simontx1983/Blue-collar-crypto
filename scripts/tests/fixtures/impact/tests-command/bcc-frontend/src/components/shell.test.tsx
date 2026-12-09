import Shell from "./Shell";

it("imports a hop-3 module: an indirect candidate at hop 4", () => {
  expect(typeof Shell).toBe("function");
});
