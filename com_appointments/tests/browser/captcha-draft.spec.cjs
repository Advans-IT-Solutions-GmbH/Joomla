// The details step with the Default Captcha in real browsers. The server loads the captcha's
// script on the date-and-time step too (BookingCaptcha::assets), so booking.js exchanges the
// details step in place and the widget, a custom element like Joomla's proof-of-work captcha,
// starts by itself. The details typed so far stay in the page only: nothing goes into the
// browser's storage, and a captcha answer never comes back. A synthetic event type
// (prefill-fixture.php) and a synthetic captcha (captcha-fixture.php) on a disposable site.
const { test, expect } = require('@playwright/test');
const fs = require('node:fs');

const fixture = JSON.parse(fs.readFileSync(process.env.CAPTCHA_DRAFT_FIXTURE, 'utf8'));

async function chooseTime(page) {
    await expect(page.locator('#appointment-time-form')).toBeVisible();
    // Days ahead, as in prefill.spec.cjs: the minimum notice never passes the chosen time.
    if (!await page.locator('label.com-appointments-slot-time').first().isVisible()) {
        const title = page.locator('#appointment-calendar-title');
        const month = await title.textContent();
        await page.locator('a.com-appointments-calendar-next').click();
        await expect(title).not.toHaveText(month);
        await expect(page.locator('[data-appointments-picker][aria-busy="true"]')).toHaveCount(0);
        await page.locator('a.com-appointments-day-available').last().click();
    }
    // The last time of the day: the first can be inside the minimum notice by now.
    const slot = page.locator('label.com-appointments-slot-time').last();
    await expect(slot).toBeVisible();
    await slot.click();
    const next = page.locator('.com-appointments-slot-next:visible').first();
    await expect(next).toBeEnabled();
    await next.click();
    await expect(page.locator('#appointment-details-form')).toBeVisible();
    await expect(page.locator('#appointment-details-form [data-appointments-captcha]')).toHaveCount(1);
}

test('a details step with a captcha is exchanged in place and keeps the typed details in the page only', async ({ page }) => {
    await page.goto(fixture.path, { waitUntil: 'load' });
    // The widget's script is on the page before any widget is.
    await expect(page.locator('advans-test-captcha')).toHaveCount(0);
    expect(await page.evaluate(() => customElements.get('advans-test-captcha') !== undefined)).toBe(true);
    await page.evaluate(() => { window.sameDocument = true; });

    await chooseTime(page);
    // Exchanged in place, and the widget started by itself in the adopted step.
    expect(await page.evaluate(() => window.sameDocument === true)).toBe(true);
    await expect(page.locator('#appointment-details-form advans-test-captcha[data-started]')).toHaveCount(1);
    await expect(page.locator('#appointment-details-form input#booking-captcha[name="captcha"]')).toHaveCount(1);

    await page.locator('#booking-first_name').fill('Draft');
    await page.locator('#booking-last_name').fill('Kept');
    await page.evaluate(() => { document.querySelector('#booking-captcha').value = 'answer-of-this-step'; });

    // Back to the times and on to a time again, all in the same page.
    await page.locator('a.com-appointments-back[data-appointments-step]').click();
    await expect(page.locator('#appointment-time-form')).toBeVisible();
    await chooseTime(page);

    expect(await page.evaluate(() => window.sameDocument === true)).toBe(true);
    await expect(page.locator('#booking-first_name')).toHaveValue('Draft');
    await expect(page.locator('#booking-last_name')).toHaveValue('Kept');
    // A fresh widget: the answer of the earlier step does not come back.
    await expect(page.locator('#booking-captcha')).toHaveValue('');
    // Nothing typed reaches the browser's storage or the address.
    const stored = await page.evaluate(() => [window.sessionStorage, window.localStorage]
        .map((storage) => Object.keys(storage).map((key) => key + '=' + storage.getItem(key)).join('\n')).join('\n'));
    expect(stored).not.toContain('Draft');
    expect(stored).not.toContain('Kept');
    expect(page.url()).not.toContain('Draft');
});
