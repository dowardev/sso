/// <reference types="cypress" />

/**
 * Fill an Ionic `ion-input` the way a browser does.
 *
 * The native input of an Ionic input carries no opacity of its own (the
 * floating label is what the user sees), and typing into it directly does
 * not reach the Vue model: the component publishes its value through the
 * `ionInput` event, and that is the event its wrapper listens to. Setting
 * the value on the component and dispatching that event is what the
 * component itself does when a person types.
 */
Cypress.Commands.add('fillIonInput', (index: number, value: string) => {
  cy.get('ion-input')
    .eq(index)
    .then(($el) => {
      const input = $el[0] as HTMLIonInputElement;
      input.value = value;
      input.dispatchEvent(new CustomEvent('ionInput', { detail: { value }, bubbles: true }));
    });
});

declare global {
  // eslint-disable-next-line @typescript-eslint/no-namespace
  namespace Cypress {
    interface Chainable {
      fillIonInput(index: number, value: string): Chainable<void>;
    }
  }
}
