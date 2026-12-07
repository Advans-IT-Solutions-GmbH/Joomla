// The prefill link of the booking page (booking.js, makePrefill): reading the fragment, removing
// it from the address, keeping the values per tab and event type, splitting the telephone number
// and filling only empty, visible text fields. Runs the shipped script in a VM with a small fake DOM.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', 'media', 'com_appointments', 'js', 'booking.js'), 'utf8');

function load({ hash = '', storage = new Map(), storageThrows = false, setItemThrows = false, removeItemThrows = false } = {}) {
    let factory = null;
    const history = [];
    // The page's own instance runs while the script is evaluated; the fragment is set afterwards
    // for the instance under test.
    const location = {
        hash: '',
        get href() { return 'https://site.test/booking?id=3' + (this.hash ? (this.hash.startsWith('#') ? this.hash : '#' + this.hash) : ''); },
    };
    const sessionStorage = {
        getItem: (key) => (storage.has(key) ? storage.get(key) : null),
        setItem: (key, value) => {
            if (setItemThrows) {
                throw new Error('QuotaExceededError');
            }
            storage.set(key, String(value));
        },
        removeItem: (key) => {
            if (removeItemThrows) {
                throw new Error('SecurityError');
            }
            storage.delete(key);
        },
    };
    class Event {
        constructor(type) { this.type = type; }
    }
    const window = {
        location,
        history: {
            state: null,
            replaceState(state, title, address) {
                history.push(address);
                const at = address.indexOf('#');
                location.hash = at >= 0 ? address.slice(at) : '';
            },
        },
        Event,
        addEventListener() {},
        get sessionStorage() {
            if (storageThrows) {
                throw new Error('SecurityError');
            }
            return sessionStorage;
        },
    };
    const document = { readyState: 'loading', addEventListener() {}, querySelectorAll: () => [], querySelector: () => null };
    const context = {
        window, document, URLSearchParams, Event,
        appointmentsBookingTest: (exports) => { factory = exports.makePrefill; },
    };
    context.globalThis = context;
    vm.runInNewContext(source, context);
    assert.equal(typeof factory, 'function', 'booking.js hands the factory to the test hook');
    location.hash = hash;

    return { prefill: factory(window, document), window, history, storage };
}

// A minimal element: enough of the DOM for fill() and fillPhone().
function element(tag, attributes = {}, { hiddenBy = false, parent = null } = {}) {
    const node = {
        tagName: tag.toUpperCase(),
        type: attributes.type || (tag === 'textarea' ? 'textarea' : tag === 'select' ? 'select-one' : 'text'),
        value: attributes.value || '',
        disabled: false,
        readOnly: false,
        attributes,
        events: [],
        options: (attributes.options || []).map((value) => ({ value })),
        parent,
        getAttribute(name) { return Object.prototype.hasOwnProperty.call(this.attributes, name) ? this.attributes[name] : null; },
        dispatchEvent(event) { this.events.push(event.type); return true; },
        closest(selector) {
            if (selector === '.com-appointments-tel') {
                return this.parent;
            }
            return hiddenBy ? {} : null;
        },
    };

    return node;
}

function form(elements) {
    const byId = new Map(elements.filter((item) => item.attributes.id).map((item) => [item.attributes.id, item]));

    return {
        querySelector(selector) {
            if (selector.startsWith('#')) {
                return byId.get(selector.slice(1)) || null;
            }
            const prefill = /^\[data-appointments-prefill="(\w+)"\]$/.exec(selector);
            if (prefill) {
                return elements.find((item) => item.attributes['data-appointments-prefill'] === prefill[1]) || null;
            }
            return null;
        },
        querySelectorAll(selector) {
            return selector === 'input.com-appointments-tel-number'
                ? elements.filter((item) => item.attributes.class === 'com-appointments-tel-number') : [];
        },
    };
}

function root(eventtype, detailsForm) {
    return {
        getAttribute: (name) => (name === 'data-appointments-eventtype' ? eventtype : null),
        querySelector: (selector) => (selector === '#appointment-details-form' ? detailsForm : null),
    };
}

function telGroup(codes, { fixed = '' } = {}) {
    const group = { select: null, fixed: null };
    group.querySelector = (selector) => (selector === 'select' ? group.select : selector === 'input[type="hidden"]' ? group.fixed : null);
    if (fixed) {
        group.fixed = element('input', { type: 'hidden', value: fixed });
    } else {
        group.select = element('select', { id: 'booking-phone-country', options: ['', ...codes], value: '41' });
        group.select.value = '41';
    }

    return group;
}

const closeLink = '#first_name=Anna+Maria&last_name=M%C3%BCller&email=anna%40example.org&phone=+41+99+123+45+67'
    + '&company=M%C3%BCller+%26+Co.%20AG&title=Head+of+QA&f7=Line%0Atwo&f9=hidden&utm_source=x';

test('reads a prefill fragment URL-decoded, with + and %20 as spaces', () => {
    const { prefill } = load();
    const values = prefill.parse(closeLink);

    assert.deepEqual({ ...values }, {
        first_name: 'Anna Maria', last_name: 'Müller', email: 'anna@example.org', phone: '+41 99 123 45 67',
        company: 'Müller & Co. AG', title: 'Head of QA', f7: 'Line\ntwo', f9: 'hidden',
    });
    assert.equal(prefill.parse('#phone=%2B49%2030%20123456').phone, '+49 30 123456');
});

test('leaves section fragments, unknown keys, unresolved merge fields and empty values out', () => {
    const { prefill } = load();

    assert.equal(prefill.parse('#appointment-picker'), null);
    assert.equal(prefill.parse('#utm_source=x&foo=bar'), null);
    assert.equal(prefill.parse(''), null);
    assert.deepEqual({ ...prefill.parse('#first_name=&title={{contact.title}}&f0=x&f12a=y&email=a%40b.ch') }, { email: 'a@b.ch' });
    assert.deepEqual({ ...prefill.parse('#first_name=' + 'x'.repeat(40000)) }, {}, 'An oversized prefill fragment gives no values');
    assert.equal(prefill.parse('#section-' + 'x'.repeat(40000) + '=1'), null, 'An oversized fragment without a prefill key is none');
    assert.equal(Array.from(prefill.parse('#title=' + 'é'.repeat(9000)).title).length, 8000);
    assert.equal(prefill.parse('#first_name=%E0%A4%A&last_name=Ok').last_name, 'Ok', 'A broken escape never throws');
    assert.equal(prefill.parse('#first_name=A%00B%1FC').first_name, 'A B C', 'Control characters become spaces');
    // Zero-width characters, bidi embeddings/overrides/isolates and the byte order mark are removed.
    assert.equal(prefill.parse('#company=%E2%80%8BAc%E2%80%8Dme%E2%80%AEevil%E2%80%AC%E2%81%A6x%E2%81%A9%EF%BB%BF%E2%80%8F').company, 'Acmeevilx');
    assert.deepEqual({ ...prefill.parse('#title=%E2%80%8B%E2%80%AE') }, {}, 'A value of only invisible marks is empty');
});

test('splits a whole telephone number into the calling code and the number', () => {
    const { prefill } = load();
    const codes = ['1', '41', '49', '423', '1242'];

    assert.deepEqual({ ...prefill.splitPhone('+41 99 123 45 67', codes) }, { code: '41', number: '99 123 45 67' });
    assert.deepEqual({ ...prefill.splitPhone('0041 (0)99 123 45 67', codes) }, { code: '41', number: '99 123 45 67' });
    assert.deepEqual({ ...prefill.splitPhone('+423-123 45 67', codes) }, { code: '423', number: '123 45 67' });
    assert.deepEqual({ ...prefill.splitPhone('+4930123456', codes) }, { code: '49', number: '30123456' });
    assert.deepEqual({ ...prefill.splitPhone('099 123 45 67', codes) }, { code: '', number: '099 123 45 67' });
    assert.deepEqual({ ...prefill.splitPhone('+999 1234', codes) }, { code: '', number: '+999 1234' });
});

test('removes the fragment from the address at once and binds the values to the event type', () => {
    const { prefill, window, history, storage } = load({ hash: closeLink });

    prefill.capture();
    assert.equal(window.location.hash, '');
    assert.deepEqual(history, ['https://site.test/booking?id=3']);
    assert.equal(storage.size, 0, 'Nothing is stored before the event type is known');

    prefill.init([root('3', null)]);
    const entry = JSON.parse(storage.get('com_appointments.prefill'));
    assert.equal(entry.eventtype, '3');
    assert.equal(entry.values.company, 'Müller & Co. AG');
    assert.equal(JSON.stringify(entry).includes('utm_source'), false);
});

test('removes an oversized prefill fragment at once and discards its values', () => {
    const { prefill, window, history, storage } = load({ hash: '#email=a%40b.ch&first_name=' + 'x'.repeat(40000) });

    prefill.capture();
    assert.equal(window.location.hash, '');
    assert.deepEqual(history, ['https://site.test/booking?id=3']);

    prefill.init([root('3', null)]);
    const entry = JSON.parse(storage.get('com_appointments.prefill') || 'null');
    assert.equal(JSON.stringify(entry || {}).includes('a@b.ch'), false, 'No value of the oversized fragment is kept');
});

test('keeps a section fragment in the address', () => {
    const { prefill, window, history } = load({ hash: '#appointment-picker' });

    prefill.capture();
    assert.equal(window.location.hash, '#appointment-picker');
    assert.deepEqual(history, []);
});

test('fills only empty, visible fields of its own event type, phone split', () => {
    const { prefill } = load({ hash: closeLink });
    prefill.capture();
    prefill.init([root('3', null)]);

    const group = telGroup(['1', '41', '49']);
    const fields = [
        element('input', { id: 'booking-first_name', type: 'text', maxlength: '255' }),
        element('input', { id: 'booking-last_name', type: 'text', value: 'Typed' }),
        element('input', { id: 'booking-email', type: 'email' }),
        element('input', { id: 'booking-phone', type: 'tel', class: 'com-appointments-tel-number', maxlength: '40' }, { parent: group }),
        element('input', { id: 'booking-field-5', type: 'text', 'data-appointments-prefill': 'company', maxlength: '6' }),
        element('textarea', { id: 'booking-field-6', 'data-appointments-prefill': 'title' }),
        element('input', { id: 'booking-field-7', type: 'text' }),
        element('input', { id: 'booking-field-9', type: 'text' }, { hiddenBy: true }),
    ];
    group.select.attributes.id = 'booking-phone-country';
    const details = form(fields);

    prefill.apply(root('4', details));
    assert.equal(fields[0].value, '', 'Another event type is not filled');

    prefill.apply(root('3', details));
    assert.equal(fields[0].value, 'Anna Maria');
    assert.deepEqual(fields[0].events, ['input', 'change']);
    assert.equal(fields[1].value, 'Typed', 'A typed value is never replaced');
    assert.equal(fields[2].value, 'anna@example.org');
    assert.equal(group.select.value, '41');
    assert.equal(fields[3].value, '99 123 45 67');
    assert.equal(fields[4].value, 'Müller', 'Cut at the length of the field');
    assert.equal(fields[5].value, 'Head of QA');
    assert.equal(fields[6].value, 'Line two', 'A single-line field gets one line');
    assert.equal(fields[7].value, '', 'A hidden field is never filled');
});

test('never fills hidden inputs, the consent, guests or a field of another type', () => {
    const { prefill } = load({ hash: '#first_name=A&f3=B&f4=C&company=D' });
    prefill.capture();
    prefill.init([root('1', null)]);
    const fields = [
        element('input', { id: 'booking-first_name', type: 'hidden' }),
        element('input', { id: 'booking-field-3', type: 'checkbox' }),
        element('input', { id: 'booking-field-4', type: 'text', name: 'website' }),
        element('input', { type: 'text', name: 'consent', 'data-appointments-prefill': 'company' }),
    ];

    prefill.apply(root('1', form(fields)));
    fields.forEach((field) => assert.equal(field.value, ''));
});

test('a fixed calling code takes only numbers of that code', () => {
    const { prefill } = load({ hash: '#phone=%2B49+30+123456' });
    prefill.capture();
    prefill.init([root('1', null)]);
    const group = telGroup([], { fixed: '41' });
    const number = element('input', { id: 'booking-phone', type: 'tel', class: 'com-appointments-tel-number' }, { parent: group });

    prefill.apply(root('1', form([number])));
    assert.equal(number.value, '', 'A number of another country is left to the visitor');

    const other = load({ hash: '#phone=+41+79+000+00+00' });
    other.prefill.capture();
    other.prefill.init([root('1', null)]);
    const matching = element('input', { id: 'booking-phone', type: 'tel', class: 'com-appointments-tel-number' }, { parent: telGroup([], { fixed: '41' }) });
    other.prefill.apply(root('1', form([matching])));
    assert.equal(matching.value, '79 000 00 00');
});

test('keeps the values after a refused booking and deletes them after a successful one', () => {
    const storage = new Map();
    const first = load({ hash: '#first_name=Anna', storage });
    first.prefill.capture();
    first.prefill.init([root('3', null)]);

    first.prefill.submitted();
    // The booking page of the event type again: the submission was refused.
    const refused = load({ storage });
    refused.prefill.capture();
    refused.prefill.init([root('3', null)]);
    assert.equal(JSON.parse(storage.get('com_appointments.prefill')).values.first_name, 'Anna');
    assert.equal(JSON.parse(storage.get('com_appointments.prefill')).submitted, undefined);

    refused.prefill.submitted();
    // The confirmation: no booking step on the page.
    const confirmed = load({ storage });
    confirmed.prefill.capture();
    confirmed.prefill.init([]);
    assert.equal(storage.has('com_appointments.prefill'), false);
});

test('works for the page itself when the session storage is blocked', () => {
    const { prefill, window } = load({ hash: '#first_name=Anna', storageThrows: true });
    prefill.capture();
    assert.equal(window.location.hash, '');
    prefill.init([root('3', null)]);
    const name = element('input', { id: 'booking-first_name', type: 'text' });
    prefill.apply(root('3', form([name])));
    assert.equal(name.value, 'Anna');
});

test('keeps the values of the link for the page when the session storage refuses the write', () => {
    // Reads still work and an older link is stored: its values must not replace the new ones.
    const storage = new Map([['com_appointments.prefill', JSON.stringify({ eventtype: '3', values: { first_name: 'Older' } })]]);
    const { prefill, window } = load({ hash: '#first_name=Anna&last_name=Muster', storage, setItemThrows: true });
    prefill.capture();
    assert.equal(window.location.hash, '');
    prefill.init([root('3', null)]);
    assert.equal(prefill.read().values.first_name, 'Anna');
    assert.equal(storage.has('com_appointments.prefill'), false, 'The older entry that could not be replaced is removed');

    const fields = [element('input', { id: 'booking-first_name', type: 'text' }), element('input', { id: 'booking-last_name', type: 'text' })];
    prefill.apply(root('3', form(fields)));
    assert.equal(fields[0].value, 'Anna');
    assert.equal(fields[1].value, 'Muster');

    // The marker of a sent booking stays with the page as well.
    prefill.submitted();
    assert.equal(prefill.read().submitted, true);
});

test('keeps the values of the link when the storage refuses the write and the removal', () => {
    const storage = new Map([['com_appointments.prefill', JSON.stringify({ eventtype: '3', values: { first_name: 'Older' } })]]);
    const { prefill } = load({ hash: '#first_name=Anna', storage, setItemThrows: true, removeItemThrows: true });
    prefill.capture();
    prefill.init([root('3', null)]);
    const name = element('input', { id: 'booking-first_name', type: 'text' });
    prefill.apply(root('3', form([name])));
    assert.equal(name.value, 'Anna', 'The stale stored entry is never read on this page');
});

test('a deleted entry stays deleted for the page when the storage refuses the removal', () => {
    const storage = new Map([['com_appointments.prefill', JSON.stringify({ eventtype: '3', values: { first_name: 'Anna' }, submitted: true })]]);
    // The confirmation: no booking step on the page, so the values of the sent booking are deleted.
    const { prefill } = load({ storage, removeItemThrows: true });
    prefill.capture();
    prefill.init([]);
    assert.equal(prefill.read(), null);
    const name = element('input', { id: 'booking-first_name', type: 'text' });
    prefill.apply(root('3', form([name])));
    assert.equal(name.value, '', 'A deleted entry fills nothing, although the storage still holds it');

    // A link without an event type on the page is dropped, also against a stored older entry.
    const dropped = load({ hash: '#first_name=Berta', storage, removeItemThrows: true });
    dropped.prefill.capture();
    dropped.prefill.init([]);
    assert.equal(dropped.prefill.read(), null);
});

test('a page restored after the confirmation fills nothing', () => {
    // The storage works: the confirmation deletes the values, and the restored booking page sees that.
    const storage = new Map();
    const booking = load({ hash: '#first_name=Anna', storage });
    booking.prefill.capture();
    booking.prefill.init([root('3', null)]);
    booking.prefill.submitted();
    const confirmed = load({ storage });
    confirmed.prefill.capture();
    confirmed.prefill.init([]);
    booking.prefill.restored();
    assert.equal(booking.prefill.read(), null);
    const name = element('input', { id: 'booking-first_name', type: 'text' });
    booking.prefill.apply(root('3', form([name])));
    assert.equal(name.value, '', 'The details of the completed booking do not come back');

    // The storage refuses writes: the page's own copy of a sent booking is dropped on restoration.
    const refusing = load({ hash: '#first_name=Anna', setItemThrows: true });
    refusing.prefill.capture();
    refusing.prefill.init([root('3', null)]);
    refusing.prefill.restored();
    assert.equal(refusing.prefill.read().values.first_name, 'Anna', 'Before a booking is sent the values stay');
    refusing.prefill.submitted();
    refusing.prefill.restored();
    assert.equal(refusing.prefill.read(), null);

    // The same without any session storage.
    const blocked = load({ hash: '#first_name=Anna', storageThrows: true });
    blocked.prefill.capture();
    blocked.prefill.init([root('3', null)]);
    blocked.prefill.submitted();
    blocked.prefill.restored();
    assert.equal(blocked.prefill.read(), null);
});

test('a page restored after a confirmation that could not delete the values fills nothing', () => {
    // The booking page writes to the storage; the confirmation reads it, but its removal is refused.
    const storage = new Map();
    const booking = load({ hash: '#first_name=Anna', storage });
    booking.prefill.capture();
    booking.prefill.init([root('3', null)]);
    booking.prefill.submitted();
    const confirmed = load({ storage, removeItemThrows: true });
    confirmed.prefill.capture();
    confirmed.prefill.init([]);
    assert.equal(JSON.parse(storage.get('com_appointments.prefill')).submitted, true, 'The storage still holds the sent booking');

    booking.prefill.restored();
    assert.equal(booking.prefill.read(), null);
    assert.equal(storage.has('com_appointments.prefill'), false, 'The restored page deletes the entry of the sent booking');
    const name = element('input', { id: 'booking-first_name', type: 'text' });
    booking.prefill.apply(root('3', form([name])));
    assert.equal(name.value, '', 'The details of the completed booking do not come back');

    // The restored page cannot remove the entry either: it stays deleted for this page.
    const stuck = new Map([['com_appointments.prefill', JSON.stringify({ eventtype: '3', values: { first_name: 'Anna' }, submitted: true })]]);
    const refusing = load({ storage: stuck, removeItemThrows: true });
    assert.equal(refusing.prefill.read().submitted, true);
    refusing.prefill.restored();
    assert.equal(refusing.prefill.read(), null);
    assert.equal(stuck.has('com_appointments.prefill'), true);
    const other = element('input', { id: 'booking-first_name', type: 'text' });
    refusing.prefill.apply(root('3', form([other])));
    assert.equal(other.value, '', 'A deleted entry fills nothing, although the storage still holds it');

    // A newer entry that was not sent stays, in the storage and for the restored page.
    const newer = new Map();
    const earlier = load({ hash: '#first_name=Anna', storage: newer });
    earlier.prefill.capture();
    earlier.prefill.init([root('3', null)]);
    earlier.prefill.submitted();
    const later = load({ hash: '#first_name=Berta', storage: newer });
    later.prefill.capture();
    later.prefill.init([root('3', null)]);
    earlier.prefill.restored();
    assert.equal(earlier.prefill.read().values.first_name, 'Berta');
    assert.equal(JSON.parse(newer.get('com_appointments.prefill')).values.first_name, 'Berta');

    // A refused booking took the mark off: the restored earlier page keeps the values.
    const kept = new Map();
    const sent = load({ hash: '#first_name=Anna', storage: kept });
    sent.prefill.capture();
    sent.prefill.init([root('3', null)]);
    sent.prefill.submitted();
    const refused = load({ storage: kept });
    refused.prefill.capture();
    refused.prefill.init([root('3', null)]);
    sent.prefill.restored();
    assert.equal(sent.prefill.read().values.first_name, 'Anna');
    assert.equal(kept.has('com_appointments.prefill'), true);

    // The page's own copy is dropped alone: an entry another page stored since is not removed.
    const shared = new Map();
    const alone = load({ hash: '#first_name=Anna', storage: shared, setItemThrows: true });
    alone.prefill.capture();
    alone.prefill.init([root('3', null)]);
    alone.prefill.submitted();
    shared.set('com_appointments.prefill', JSON.stringify({ eventtype: '3', values: { first_name: 'Berta' } }));
    alone.prefill.restored();
    assert.equal(alone.prefill.read(), null);
    assert.equal(JSON.parse(shared.get('com_appointments.prefill')).values.first_name, 'Berta');
});

test('reads the stored entry until the page writes', () => {
    const storage = new Map([['com_appointments.prefill', JSON.stringify({ eventtype: '3', values: { first_name: 'Anna' } })]]);
    const { prefill } = load({ storage });
    prefill.capture();
    prefill.init([root('3', null)]);
    assert.equal(prefill.read().values.first_name, 'Anna');
    storage.set('com_appointments.prefill', 'not json');
    assert.equal(prefill.read(), null, 'An unreadable stored entry gives no values');
    assert.match(source, /window\.addEventListener\('pageshow', \(event\) => \{\s+if \(event\.persisted\) \{\s+prefill\.restored\(\);/);
});
