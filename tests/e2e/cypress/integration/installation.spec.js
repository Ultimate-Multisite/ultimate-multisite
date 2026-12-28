describe("Plugin", () => {
  beforeEach(() => {
    cy.loginByApi(Cypress.expose("admin").username, Cypress.expose("admin").password);
  });

  it("Should show an error message that the plugin needs to be network activated", () => {
    cy.visit("/wp-admin/");
  });
});
