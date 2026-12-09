// The details step with the Default Captcha in real browsers. A step with a captcha opens as a
// whole page (booking.js loadStep), because the widget needs the script its plugin adds to the page
// head. The details typed so far go along in the session storage of the tab, bound to the event
// type, are restored once and removed, never carry the captcha answer and never reach another
// event type. Two synthetic event types (prefill-fixture.php) and a synthetic captcha
// (captcha-fixture.php) on a disposable site.
const { test, expect } = require('@playwright/test');
const fs = require('node:fs');

const fixture = JSON.parse(fs.readFileSync(process.env.CAPTCHA_DRAFT_FIXTURE, 'utf8'));
const carryKey = 'com_appointments.booking.carry';

async function chooseTime(page, which) {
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
    const slots = page.locator('label.com-appointments-slot-time');
    await expect(slots.first()).toBeVisible();
    // DOM clicks: after a whole-page load Chromium does not report these controls as stable for a
    // while (the step scrolls into view); the same handlers of booking.js run.
    const slot = which === 'first' ? slots.first() : slots.last();
    await expect(slot).toBeVisible();
    await slot.evaluate((label) => label.click());
    const next = page.locator('.com-appointments-slot-next:visible').first();
    await expect(next).toBeEnabled();
    await next.evaluate((button) => button.click());
    await expect(page.locator('#appointment-details-form')).toBeVisible();
    await expect(page.locator('#appointment-details-form [data-appointments-captcha]')).toHaveCount(1);
}

test('a details step with a captcha opens as a whole page and keeps the typed details once', async ({ page }) => {
    await page.goto(fixture.first.path, { waitUntil: 'domcontentloaded' });
    await chooseTime(page, 'last');
    await page.locator('#booking-first_name').fill('Draft');
    await page.locator('#booking-last_name').fill('Kept');
    // The test captcha field is hidden: an answer typed into it must not travel along.
    await page.evaluate(() => { document.querySelector('#booking-captcha').value = 'answer-of-this-page'; });

    // Back to the times is exchanged in the page; continuing with a captcha loads a whole page.
    // The link back to the times of step 2 (the picker has its own, hidden here).
    await page.waitForLoadState('load');
    // Chromium keeps reporting the link as not yet stable after the whole-page load (the page
    // scrolls to the step); a DOM click runs the same booking.js handler.
    const back = page.locator('a.com-appointments-back[data-appointments-step]');
    await expect(back).toBeAttached();
    await back.evaluate((link) => link.click());
    await expect(page.locator('#appointment-time-form')).toBeVisible();
    await page.evaluate(() => { window.sameDocument = true; });
    // The last time again, as prefill.spec.cjs does: the first time of the day can be inside
    // the minimum notice by now and is then not offered as a usable choice.
    await chooseTime(page, 'last');

    expect(await page.evaluate(() => window.sameDocument === true)).toBe(false);
    await expect(page.locator('#booking-first_name')).toHaveValue('Draft');
    await expect(page.locator('#booking-last_name')).toHaveValue('Kept');
    await expect(page.locator('#booking-captcha')).toHaveValue('');
    expect(await page.evaluate((key) => window.sessionStorage.getItem(key), carryKey)).toBeNull();
    expect(page.url()).not.toContain('Draft');
});

test('a draft of one event type is not restored on another and is removed', async ({ page }) => {
    await page.goto(fixture.first.path, { waitUntil: 'domcontentloaded' });
    await page.evaluate(([key, eventtype]) => window.sessionStorage.setItem(key, JSON.stringify({
        eventtype, values: [['booking-first_name', 'Elsewhere']],
    })), [carryKey, String(fixture.first.event)]);

    await page.goto(fixture.second.path, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('#appointment-time-form')).toBeVisible();
    expect(await page.evaluate((key) => window.sessionStorage.getItem(key), carryKey)).toBeNull();
    await chooseTime(page, 'last');
    await expect(page.locator('#booking-first_name')).toHaveValue('');
});
