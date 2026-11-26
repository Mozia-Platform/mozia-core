/**
 * The browser suite's target, resolved once and refused unless it was chosen on purpose.
 *
 * There is no default: a suite that falls back to a well-known local port can drive a
 * developer's own Mozia instance instead of the disposable stack. Port 8088 is refused
 * outright because it is the conventional port of a local playground; set
 * MOZIA_E2E_ALLOW_PORT_8088=true only when 8088 really is the disposable stack.
 */
export function integrationBaseUrl(): string {
    const raw = process.env.MOZIA_INTEGRATION_BASE_URL;

    if (!raw) {
        throw new Error(
            'MOZIA_INTEGRATION_BASE_URL is not set. Point it at the disposable integration stack ' +
                '(scripts/integration.sh exports it from .env.integration).',
        );
    }

    const url = new URL(raw);

    if (
        url.port === '8088' &&
        process.env.MOZIA_E2E_ALLOW_PORT_8088 !== 'true'
    ) {
        throw new Error(
            `Refusing ${raw}: port 8088 is reserved for a local playground. Use another port ` +
                'for the integration stack, or set MOZIA_E2E_ALLOW_PORT_8088=true if it is disposable.',
        );
    }

    return url.origin;
}
