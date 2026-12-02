import contract from "./__contracts__/fx-panel.contract.json";

it("matches the shared fixture", () => {
  expect(contract.contract).toBe("GET /bcc/v1/fx-panel");
});
