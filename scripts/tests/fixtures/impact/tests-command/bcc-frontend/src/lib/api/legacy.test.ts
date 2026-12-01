import { getLegacy } from "@/lib/api/top-endpoints";

it("imports only an export the change deletes", () => {
  expect(typeof getLegacy).toBe("function");
});
