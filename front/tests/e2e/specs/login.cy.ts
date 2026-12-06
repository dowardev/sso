/// <reference types="cypress" />

/**
 * End-to-end smoke of the login surface.
 *
 * The spec that used to live here was the Ionic starter one: it asserted
 * "Ready to create an app?" inside a `#container` element, and neither the
 * text nor the element exists in this app. It could never pass, and no CI
 * job ran it either.
 *
 * These specs assert what a user actually sees. The sign-in half only
 * applies to a fresh environment, where no user exists yet: it creates the
 * first administrator through the public setup endpoint and signs in with
 * it. In an environment that already has users it is skipped with a log
 * line, so the suite stays useful in both cases.
 */

const FIRST_ADMIN = {
  name: 'E2E Admin',
  user: 'e2e-admin',
  email: 'e2e-admin@example.test',
  password: 'E2ePassw0rd!2026',
};

const USER_INPUT = 'input[placeholder="Ingresa tu usuario"]';
const PASSWORD_INPUT = 'input[placeholder="Ingresa tu contraseña"]';

describe('login', () => {
  it('sends the root path to the login page and renders the credentials form', () => {
    cy.visit('/');

    cy.location('pathname').should('eq', '/login');
    cy.contains('ion-title', 'Iniciar Sesión').should('be.visible');
    cy.get(USER_INPUT).should('be.visible');
    cy.get(PASSWORD_INPUT).should('be.visible');
  });

  it('signs the first administrator in', function () {
    cy.request('/api/setup/status').then((status) => {
      if (status.body?.setup_completed) {
        this.skip();
      }

      cy.request({
        method: 'POST',
        url: '/api/setup/admin',
        body: {
          ...FIRST_ADMIN,
          password_confirmation: FIRST_ADMIN.password,
        },
      })
        .its('status')
        .should('eq', 201);
    });

    cy.visit('/login');
    cy.get(USER_INPUT).type(FIRST_ADMIN.user);
    cy.get(PASSWORD_INPUT).type(FIRST_ADMIN.password, { log: false });
    cy.get('ion-button[type="submit"]').click();

    // The session is stored and the router leaves the login page.
    cy.window().then((win) => {
      expect(win.localStorage.getItem('token')).to.not.be.null;
    });
    cy.location('pathname').should('not.eq', '/login');
  });
});
