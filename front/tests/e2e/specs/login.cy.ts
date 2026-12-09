/// <reference types="cypress" />

/**
 * End-to-end smoke of the login surface.
 *
 * The spec that used to live here was the Ionic starter one: it asserted
 * "Ready to create an app?" inside a `#container` element, and neither the
 * text nor the element exists in this app. It could never pass, and no CI
 * job ran it either.
 *
 * These specs assert what a user actually sees. They read the setup state
 * first, because the application itself does: until the first administrator
 * exists, the router sends every visitor to the setup wizard, so the login
 * form is only reachable in an environment that was already set up.
 */

const FIRST_ADMIN = {
  name: 'E2E Admin',
  user: 'e2e-admin',
  email: 'e2e-admin@example.test',
  password: 'E2ePassw0rd!2026',
};

// The submit button of the credentials step.
const SUBMIT_BUTTON = 'ion-button.auth-submit';

/**
 * Whether the application was already set up, i.e. whether it has a user.
 * The sign-in half of the suite only applies when it does not.
 */
function setupCompleted(): Cypress.Chainable<boolean> {
  return cy.request('/api/setup/status').then((response) => Boolean(response.body?.setup_completed));
}

describe('login', () => {
  it('sends the root path to the login page or to the setup wizard', () => {
    cy.visit('/');

    // An environment without users is sent to the setup wizard; an
    // environment with users lands on the login page.
    cy.location('pathname').should('be.oneOf', ['/login', '/setup']);
  });

  it('signs the first administrator in', function () {
    setupCompleted().then((completed) => {
      if (completed) {
        // The environment already has users: the first administrator does
        // not exist here, so there is nothing to sign in with.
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
    cy.fillIonInput(0, FIRST_ADMIN.user);
    cy.fillIonInput(1, FIRST_ADMIN.password);
    cy.get(SUBMIT_BUTTON).click();

    // The router leaves the login page once the session is established.
    // This assertion retries, so by the time it passes the response has
    // arrived and the session is already stored.
    cy.location('pathname').should('not.eq', '/login');
    cy.window().then((win) => {
      expect(win.localStorage.getItem('token')).to.not.equal(null);
    });
  });

  it('renders the credentials form', () => {
    // By now the application is set up in either case: the environment
    // already had users, or the previous test created the first
    // administrator. So the login page is always reachable here.
    cy.visit('/login');

    cy.location('pathname').should('eq', '/login');
    cy.contains('ion-title', 'Iniciar Sesión').should('be.visible');
    cy.get('ion-input').should('have.length', 2);
    cy.get('ion-input').eq(0).should('be.visible');
    cy.get('ion-input').eq(1).should('be.visible');
    cy.get(SUBMIT_BUTTON).should('be.visible');
  });
});
