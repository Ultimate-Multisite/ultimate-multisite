const { exec } = require("child_process");

/**
 * Node side of cy.runShell(). Cypress 16 removed cy.exec().
 *
 * Always resolves with the exit code so the command can decide whether a
 * failure matters.
 */
const runShell = ({ command, timeout }) =>
	new Promise((resolve) => {
		exec(
			command,
			{ shell: "bash", timeout, maxBuffer: 10 * 1024 * 1024 },
			(error, stdout, stderr) => {
				let exitCode = 0;

				if (error) {
					exitCode = "number" === typeof error.code ? error.code : 1;
				}

				resolve({
					exitCode,
					timedOut: Boolean(error && error.killed),
					stdout: stdout.trimEnd(),
					stderr: stderr.trimEnd(),
				});
			}
		);
	});

module.exports = { runShell };
