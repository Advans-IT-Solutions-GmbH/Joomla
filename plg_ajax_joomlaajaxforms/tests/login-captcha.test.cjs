// A login form with a captcha is never sent through the AJAX login, which checks no captcha:
// the browser submits it to the task the form names. Without a captcha the AJAX login stays.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', 'media', 'js', 'joomlaajaxforms.js'), 'utf8');

function load() {
    const context = {
        console,
        URLSearchParams,
        setTimeout,
        fetchCalls: 0,
        Joomla: { getOptions: () => ({}) },
        document: {
            addEventListener() {},
            querySelectorAll: () => [],
            querySelector: () => null,
            getElementById: () => null,
            createElement: () => ({ style: {}, className: '' }),
        },
        window: { location: {} },
    };
    context.fetch = () => {
        context.fetchCalls++;

        return new Promise(() => {});
    };
    vm.createContext(context);
    vm.runInContext(source + '\n;globalThis.JoomlaAjaxForms = JoomlaAjaxForms;', context);

    return context;
}

function loginForm(selectors, dataset = {}) {
    const listeners = {};
    const form = {
        dataset,
        action: '/index.php?option=com_j2commerce&task=myprofile.login',
        style: {},
        firstChild: null,
        addEventListener(type, listener) { listeners[type] = listener; },
        insertBefore() {},
        querySelector(selector) {
            if (selector === '.ajax-message') {
                return { style: {} };
            }

            return selectors.some((wanted) => selector.split(',').map((part) => part.trim()).includes(wanted)) ? {} : null;
        },
        querySelectorAll: () => [],
    };

    return { form, submit() {
        const event = { defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
        listeners.submit(event);

        return event;
    } };
}

for (const [label, marker] of [['ALTCHA widget', 'altcha-widget'], ['captcha field', '[name="captcha"]'],
    ['com_users captcha field', '[name="jform[captcha]"]'], ['reCAPTCHA', '.g-recaptcha']]) {
    test('a login form with a ' + label + ' is submitted natively', () => {
        const context = load();
        const { form, submit } = loginForm([marker]);
        context.JoomlaAjaxForms.convertLoginForm(form);
        const event = submit();

        assert.equal(event.defaultPrevented, false);
        assert.equal(context.fetchCalls, 0);
    });
}

test('a form a template marks native is submitted natively', () => {
    const context = load();
    const { form, submit } = loginForm([], { joomlaajaxformsNative: '1' });
    context.JoomlaAjaxForms.convertLoginForm(form);
    const event = submit();

    assert.equal(event.defaultPrevented, false);
    assert.equal(context.fetchCalls, 0);
});

test('a login form without a captcha keeps the AJAX login', () => {
    const context = load();
    const { form, submit } = loginForm([]);
    context.JoomlaAjaxForms.getTokenName = () => 'token';
    context.JoomlaAjaxForms.disableSubmit = () => null;
    context.FormData = class { get() { return ''; } };
    context.JoomlaAjaxForms.convertLoginForm(form);
    const event = submit();

    assert.equal(event.defaultPrevented, true);
    assert.equal(context.fetchCalls, 1);
});

for (const [label, markers, dataset, expected] of [
    ['a login form with a captcha', ['altcha-widget'], {}, false],
    ['a login form handed over natively', [], { joomlaajaxformsNative: '1' }, false],
    ['an AJAX login form', [], {}, true],
]) {
    test('system messages of the login page are ' + (expected ? '' : 'not ') + 'moved to the guest form beside ' + label, () => {
        const context = load();
        const { form } = loginForm(markers, dataset);
        let observed = false;
        context.document.querySelectorAll = (selector) => (selector.includes('#login-form') ? [form] : []);
        context.document.getElementById = (id) => (id === 'guest-login-error' ? {}
            : id === 'system-message-container' ? { querySelectorAll: () => [] } : null);
        context.MutationObserver = class { constructor() { observed = true; } observe() {} disconnect() {} };
        context.JoomlaAjaxForms.relocateGuestFormMessages();

        assert.equal(observed, expected);
    });
}

test('an ALTCHA widget is reset after a failed attempt', () => {
    const context = load();
    let reset = 0;
    const widget = { reset() { reset++; } };
    const form = { querySelector: (selector) => (selector === 'altcha-widget' ? widget : null) };

    assert.equal(context.JoomlaAjaxForms.resetCaptcha(form), true);
    assert.equal(reset, 1);
});
