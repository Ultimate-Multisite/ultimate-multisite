import "./login";
import "./wizard";
import "./domain-mapping";

const validateWpCliCommand = (command) => {
	if ("string" !== typeof command || command.includes("\n") || command.includes("\r")) {
		throw new Error("WP-CLI commands must be a single command line.");
	}

	const argumentsList = [];
	let argument = "";
	let quote = "";
	let escaped = false;
	let hasArgument = false;
	const shellOperators = [
		"|",
		"&",
		";",
		"<",
		">",
		"(",
		")",
		"$",
		"{",
		"}",
		"[",
		"]",
		"*",
		"?",
		"!",
		"#",
		"~",
		String.fromCharCode(96),
	];

	for (const character of command) {
		if (escaped) {
			argument += character;
			escaped = false;
			hasArgument = true;
			continue;
		}

		if ("\\" === character && "'" !== quote) {
			escaped = true;
			hasArgument = true;
			continue;
		}

		if (quote) {
			if (character === quote) {
				quote = "";
			} else {
				argument += character;
			}

			hasArgument = true;
			continue;
		}

		if ("'" === character || '"' === character) {
			quote = character;
			hasArgument = true;
		} else if (/\s/.test(character)) {
			if (hasArgument) {
				argumentsList.push(argument);
				argument = "";
				hasArgument = false;
			}
		} else if (shellOperators.includes(character)) {
			throw new Error("WP-CLI commands cannot contain unquoted shell operators.");
		} else {
			argument += character;
			hasArgument = true;
		}
	}

	if (escaped || quote || !hasArgument) {
		throw new Error("WP-CLI commands must contain balanced arguments.");
	}

	argumentsList.push(argument);

	return argumentsList
		.map((item) => `'${item.replace(/'/g, "'\"'\"'")}'`)
		.join(" ");
};

const validateWpCliFilePath = (filePath) => {
	if (
		"string" !== typeof filePath ||
		filePath.includes("..") ||
		!/^[A-Za-z0-9_./-]+\.php$/.test(filePath)
	) {
		throw new Error("WP-CLI file paths must be relative PHP file paths.");
	}

	return filePath;
};

/**
 * Run a shell command on the machine running Cypress.
 * Yields { exitCode, stdout, stderr }.
 *
 * The error leaves out the command because some callers pass gateway keys.
 */
Cypress.Commands.add("runShell", (command, options = {}) => {
	const { failOnNonZeroExit = true, log = true, timeout = 60000 } = options;

	// Let the shell time out first so its output is reported.
	return cy
		.task("runShell", { command, timeout }, { log, timeout: timeout + 5000 })
		.then((result) => {
			if (failOnNonZeroExit && 0 !== result.exitCode) {
				const reason = result.timedOut
					? `timed out after ${timeout}ms`
					: `exited with code ${result.exitCode}`;

				throw new Error(
					`Shell command ${reason}.\nstdout: ${result.stdout}\nstderr: ${result.stderr}`
				);
			}

			return result;
		});
});

Cypress.Commands.add("wpCli", (command, options = {}) => {
	const safeCommand = validateWpCliCommand(command);

	cy.runShell(`pnpm exec wp-env run tests-cli wp ${safeCommand}`, {
    ...options,
    timeout: options.timeout || 60000,
  });
});

/**
 * Run a PHP file inside the wp-env container via WP-CLI eval-file.
 * Path is relative to the plugin root inside the container.
 */
Cypress.Commands.add("wpCliFile", (filePath, options = {}) => {
	const safeFilePath = validateWpCliFilePath(filePath);
	const containerPath = `/var/www/html/wp-content/plugins/ultimate-multisite/${safeFilePath}`;

	cy.runShell(`pnpm exec wp-env run tests-cli wp eval-file ${containerPath}`, {
    ...options,
    timeout: options.timeout || 60000,
  });
});

Cypress.Commands.add("loginByApi", (username, password) => {
  cy.request({
    method: "POST",
    url: "/wp-login.php",
    form: true,
    body: {
      log: username,
      pwd: password,
      "wp-submit": "Log In",
      redirect_to: "/wp-admin/",
      testcookie: 1,
    },
  });
});

Cypress.Commands.overwrite("type", (originalFn, subject, string, options) =>
  originalFn(subject, string, Object.assign({ delay: 0 }, options))
);

Cypress.Commands.add("setValue", { prevSubject: true }, (subject, value) => {
  subject[0].setAttribute("value", value);
  return subject;
});

Cypress.Commands.add("saveDraft", () => {
  cy.window().then((w) => (w.stillOnCurrentPage = true));
  cy.get("#save-post").should("not.have.class", "disabled").click();
});

Cypress.Commands.add("publishPost", () => {
  cy.window().then((w) => (w.stillOnCurrentPage = true));
  cy.get("#publish").should("not.have.class", "disabled").click();
});

Cypress.Commands.add("waitForPageLoad", () => {
  cy.window().its("stillOnCurrentPage").should("be.undefined");
  cy.get("#message .notice-dismiss").click();
});

Cypress.Commands.add("blockAutosaves", () => {
  cy.intercept("/wp-admin/admin-ajax.php", (req) => {
    if (req.body.includes("wp_autosave")) {
      req.reply({
        status: 400,
      });
    }
  }).as("adminAjax");
});

/**
 * Fill Stripe Payment Element card details inside its iframe.
 * Uses test card 4242424242424242, exp 12/30, CVC 123.
 * Must use explicit delay since Stripe's input masking needs time per keystroke
 * (the global type override sets delay: 0 which breaks Stripe inputs).
 */
Cypress.Commands.add("fillStripeCard", () => {
  // Helper to get an iframe body
  const getIframeBody = (selector) => {
    return cy
      .get(selector, { timeout: 30000 })
      .its("0.contentDocument.body")
      .should("not.be.empty")
      .then(cy.wrap);
  };

  // Stripe Payment Element can render as a single iframe or multiple iframes.
  // Check which layout we have.
  cy.get("#payment-element").then(($el) => {
    const iframes = $el.find("iframe");

    if (iframes.length >= 3) {
      // Multi-iframe layout: separate iframes for number, expiry, cvc
      getIframeBody("#payment-element iframe:eq(0)").within(() => {
        cy.get('input[name="number"], input[name="cardnumber"]')
          .first()
          .type("4242424242424242", { delay: 50 });
      });

      getIframeBody("#payment-element iframe:eq(1)").within(() => {
        cy.get('input[name="expiry"], input[name="exp-date"]')
          .first()
          .type("1230", { delay: 50 });
      });

      getIframeBody("#payment-element iframe:eq(2)").within(() => {
        cy.get('input[name="cvc"]')
          .first()
          .type("123", { delay: 50 });
      });

      // Postal code may be in a 4th iframe or within one of the above
      cy.get("#payment-element").then(($el2) => {
        if ($el2.find("iframe").length > 3) {
          getIframeBody("#payment-element iframe:eq(3)").within(() => {
            cy.get('input[name="postalCode"], input[name="postal"]')
              .first()
              .type("94105", { delay: 50 });
          });
        }
      });
    } else {
      // Single iframe layout (most common with Payment Element)
      getIframeBody("#payment-element iframe").within(() => {
        cy.get('input[name="number"], input[name="cardnumber"]')
          .first()
          .type("4242424242424242", { delay: 50 });

        cy.get('input[name="expiry"], input[name="exp-date"]')
          .first()
          .type("1230", { delay: 50 });

        cy.get('input[name="cvc"]')
          .first()
          .type("123", { delay: 50 });

        // Fill postal/ZIP code if present in the Payment Element
        cy.root().then(($body) => {
          const postalInput = $body.find('input[name="postalCode"], input[name="postal"]');
          if (postalInput.length > 0) {
            cy.wrap(postalInput.first()).type("94105", { delay: 50 });
          }
        });
      });
    }
  });
});
