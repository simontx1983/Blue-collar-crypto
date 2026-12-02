// Fixture control: names a PHP class as text; frontend tests are not
// searched for PHP names.
it("names a PHP class", () => {
  expect("FxRepo").toBe("FxRepo");
});
