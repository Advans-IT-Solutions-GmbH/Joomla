// The prefill link of the booking page in real browsers: a link with the visitor's details in the
// fragment, a time chosen in step 1, the details form of step 2 filled. The fragment leaves the
// address at once and never returns, the whole telephone number is split into calling code and
// number, and hidden fields, the consent, the guests, the honeypot and checkboxes stay untouched.
const { test, expect } = require('@playwright/test');
const fs = require('node:fs');

const fixture = JSON.parse(fs.readFileSync(process.env.PREFILL_FIXTURE, 'utf8'));
const { company, title, notes, agree } = fixture.fields;

// As a CRM sends it: "+" for spaces, "%20", an unencoded "+" before the calling code, and keys the
// page must ignore (the chosen time, the consent, the honeypot, the guests, a checkbox).
const fragment = [
    'first_name=Anna+Maria', 'last_name=M%C3%BCller', 'email=anna.mueller%40example.org',
    'phone=+49+30+901820', 'company=M%C3%BCller+%26+Co.%20AG', 'title=Head%20of+Quality',
    `f${notes}=From+the+link`, `f${agree}=1`, 'start=2030-01-01+10%3A00%3A00', 'consent=1', 'website=bot',
    'guests=x%40example.org',
].join('&');
const personal = ['Anna', 'example.org', 'first_name', '901820', 'Quality'];
const decoded = (text) => {
    try {
        return decodeURIComponent(text);
    } catch (error) {
        return text;
    }
};

async function chooseTime(page) {
    await expect(page.locator('#appointment-time-form')).toBeVisible();
    // The times of a day already shown (back from step 2), else the last day with times of the
    // next month and its last time: days ahead, so the minimum notice of the event type never
    // passes the chosen time while the test runs (the first time of today does at its boundary).
    if (!await page.locator('label.com-appointments-slot-time').first().isVisible()) {
        const title = page.locator('#appointment-calendar-title');
        const month = await title.textContent();
        await page.locator('a.com-appointments-calendar-next').click();
        await expect(title).not.toHaveText(month);
        await expect(page.locator('[data-appointments-picker][aria-busy="true"]')).toHaveCount(0);
        await page.locator('a.com-appointments-day-available').last().click();
    }
    const slot = page.locator('label.com-appointments-slot-time').last();
    await expect(slot).toBeVisible();
    const value = await page.locator('input.com-appointments-slot-input').last().inputValue();
    await slot.click();
    await page.locator('.com-appointments-slot-next:visible').first().click();
    await expect(page.locator('#appointment-details-form')).toBeVisible();

    return value;
}

async function expectPrefilled(page, start) {
    await expect(page.locator('#booking-first_name')).toHaveValue('Anna Maria');
    await expect(page.locator('#booking-last_name')).toHaveValue('Müller');
    await expect(page.locator('#booking-email')).toHaveValue('anna.mueller@example.org');
    await expect(page.locator('#booking-phone-country')).toHaveValue('49');
    await expect(page.locator('#booking-phone')).toHaveValue('30 901820');
    await expect(page.locator(`#booking-field-${company}`)).toHaveValue('Müller & Co. AG');
    await expect(page.locator(`#booking-field-${title}`)).toHaveValue('Head of Quality');
    await expect(page.locator(`#booking-field-${notes}`)).toHaveValue('From the link');
    await expect(page.locator(`#booking-field-${agree}`)).not.toBeChecked();
    await expect(page.locator('input[name="booking[start]"]')).toHaveValue(start);
    await expect(page.locator('#booking-website')).toHaveValue('');
    if (await page.locator('#booking-consent').count()) {
        await expect(page.locator('#booking-consent')).not.toBeChecked();
    }
    if (await page.locator('#booking-guests').count()) {
        await expect(page.locator('#booking-guests')).toHaveValue('');
    }
}

async function expectAddressClean(page) {
    const address = decoded(page.url());
    for (const word of personal) {
        expect(address).not.toContain(word);
    }
}

test('a prefill link fills the details of step 2 and leaves the address at once', async ({ page }) => {
    const requests = [];
    page.on('request', request => requests.push(request.url() + ' ' + (request.headers().referer || '')));

    await page.goto(`${fixture.path}#${fragment}`, { waitUntil: 'domcontentloaded' });
    await expect.poll(() => page.evaluate(() => window.location.hash)).toBe('');
    await expectAddressClean(page);
    const stored = await page.evaluate(() => JSON.parse(window.sessionStorage.getItem('com_appointments.prefill')));
    expect(stored.eventtype).toBe(String(fixture.event));
    expect(Object.keys(stored.values).sort()).toEqual(['company', 'email', `f${agree}`, `f${notes}`, 'first_name', 'last_name', 'phone', 'title'].sort());

    const start = await chooseTime(page);
    await expectPrefilled(page, start);
    await expectAddressClean(page);

    // A full page load of step 2 (link or form without the script) keeps the values of this tab.
    await page.reload();
    await expect(page.locator('#appointment-details-form')).toBeVisible();
    await expectPrefilled(page, start);

    // A value the visitor typed is never replaced, also after going back to the times and forth.
    await page.locator('#booking-first_name').fill('Annette');
    await page.locator('a.com-appointments-back').click();
    const again = await chooseTime(page);
    await expect(page.locator('#booking-first_name')).toHaveValue('Annette');
    await expect(page.locator('#booking-phone')).toHaveValue('30 901820');
    await expectAddressClean(page);

    // No request address and no Referer carried the details.
    for (const line of requests) {
        for (const word of personal) {
            expect(decoded(line)).not.toContain(word);
        }
    }

    // A successful booking deletes the values.
    if (await page.locator('#booking-consent').count()) {
        await page.locator('#booking-consent').check();
    }
    await page.waitForTimeout(2500);
    await page.locator('#appointment-details-form button[type="submit"]').click();
    await expect(page.locator('[data-appointments-result]')).toBeVisible({ timeout: 30_000 });
    expect(again).not.toBe('');
    expect(await page.evaluate(() => window.sessionStorage.getItem('com_appointments.prefill'))).toBeNull();
});

test('a section fragment is no prefill link and stays', async ({ page }) => {
    await page.goto(`${fixture.path}#appointment-picker`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('[data-appointments-picker]')).toBeVisible();
    expect(await page.evaluate(() => window.location.hash)).toBe('#appointment-picker');
    expect(await page.evaluate(() => window.sessionStorage.getItem('com_appointments.prefill'))).toBeNull();
});
