import { expect, test } from '@playwright/test';
import { documentHtml, expectForbidden, fixture, inertiaProps, statePath } from './support';

/**
 * DATA-02 in a browser.
 *
 * The question is never "did the page hide it" — it is "did the server send it". Every
 * confidentiality assertion below reads the serialized Inertia payload or the raw
 * document, because a component that chooses not to render a field is not a control.
 */
const f = fixture();
const recordsPath = `/apps/${f.app.id}/collections/${f.collection.id}/records`;

test.describe('a member with no permissions', () => {
    test.use({ storageState: statePath('nobody') });

    test('a member with no permissions cannot open the record page', async ({ page }) => {
        await expectForbidden(page, recordsPath);
    });

    test('a member with no permissions receives no record content at all', async ({ page }) => {
        await page.goto(recordsPath);

        const html = await documentHtml(page);

        expect(html).not.toContain('E2E-VISIBLE-TITLE');
        expect(html).not.toContain('hidden_fields');
    });

    test('cannot open the files page', async ({ page }) => {
        await expectForbidden(page, `/apps/${f.app.id}/files`);
    });
});

test.describe('a read-only member', () => {
    test.use({ storageState: statePath('reader') });

    test('may browse records', async ({ page }) => {
        await page.goto(recordsPath);

        const props = await inertiaProps(page);
        const records = (props.records as { data: Array<{ id: number }> }).data;

        expect(records.map((r) => r.id)).toContain(f.records.visible);
    });

    test('receives no ACL map in the payload', async ({ page }) => {
        await page.goto(recordsPath);

        const props = await inertiaProps(page);
        const records = (props.records as { data: Array<Record<string, unknown>> }).data;

        for (const record of records) {
            expect(Object.keys(record)).not.toContain('acl');
            expect(Object.keys(record)).not.toContain('created_by');
        }

        expect(await documentHtml(page)).not.toContain('hidden_fields');
    });

    test('sees a hidden field absent from the payload, not merely unpainted', async ({ page }) => {
        await page.goto(recordsPath);

        const props = await inertiaProps(page);
        const records = (props.records as { data: Array<{ id: number; data: Record<string, unknown> }> }).data;
        const redacted = records.find((r) => r.id === f.records.redacted);

        expect(redacted, 'the redacted record should still be listed').toBeTruthy();
        expect(Object.keys(redacted!.data)).toContain('title');
        expect(Object.keys(redacted!.data)).not.toContain('body');

        // And the value is nowhere in the document, encoded or otherwise.
        expect(await documentHtml(page)).not.toContain(f.records.hidden_value);
    });

    test('still sees that field on a record it is not hidden on', async ({ page }) => {
        // Without this the test above would pass against a page that simply drops every
        // `body`, which would prove the redaction is indiscriminate rather than targeted.
        await page.goto(recordsPath);

        const props = await inertiaProps(page);
        const records = (props.records as { data: Array<{ id: number; data: Record<string, unknown> }> }).data;
        const visible = records.find((r) => r.id === f.records.visible);

        expect(Object.keys(visible!.data)).toContain('body');
    });
});

test.describe('a record manager', () => {
    test.use({ storageState: statePath('manager') });

    test('receives the ACL map', async ({ page }) => {
        await page.goto(recordsPath);

        const props = await inertiaProps(page);
        const records = (props.records as { data: Array<Record<string, unknown>> }).data;
        const redacted = records.find((r) => r.id === f.records.redacted);

        expect(redacted, 'the manager should see the record that carries an ACL').toBeTruthy();
        expect(Object.keys(redacted!)).toContain('acl');
    });

    test('cannot reach the neighbouring app', async ({ page }) => {
        await expectForbidden(page, `/apps/${f.neighbour.id}/collections/${f.neighbour.collection_id}/records`);
        expect(await documentHtml(page)).not.toContain('E2E-NEIGHBOUR-SECRET');
    });
});

test.describe('a member of another app', () => {
    test.use({ storageState: statePath('outsider') });

    test('cannot reach this app at all', async ({ page }) => {
        await expectForbidden(page, recordsPath);
        await expectForbidden(page, `/apps/${f.app.id}/collections`);

        expect(await documentHtml(page)).not.toContain('E2E-VISIBLE-TITLE');
    });
});
