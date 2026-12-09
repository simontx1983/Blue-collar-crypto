import { getGone } from "@/lib/api/gone-endpoints";

it("imports a module the change deletes; the module is not in the tree", () => {
  expect(getGone()).toBe(1);
});
