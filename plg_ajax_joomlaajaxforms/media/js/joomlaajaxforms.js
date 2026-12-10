/**
 * @package     Joomla.Plugin
 * @subpackage  Ajax.JoomlaAjaxForms
 *
 * @copyright   (C) 2025-2026 Advans IT Solutions GmbH <https://advans.ch>
 * @license     GNU General Public License version 3 or later; see LICENSE.txt
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

'use strict';

/**
 * Translated text the script shows itself, or an empty string.
 *
 * The texts come from the script options the plugin (or the page) adds, or,
 * when a page loaded the script without them, from the endpoint (task
 * "texts"). The script carries no text of its own, so a site never shows a
 * message in a language other than its own.
 */
function getFormsLang(key) {
    var opts = {};

    try {
        opts = Joomla.getOptions('plg_ajax_joomlaajaxforms') || {};
    } catch (e) {
        opts = {};
    }

    return opts[key] || (JoomlaAjaxForms.texts && JoomlaAjaxForms.texts[key]) || '';
}

/**
 * Developer trace, printed only while the plugin option "Debug Output" is on.
 * Without it no trace is printed during normal use. Failed requests are still
 * reported with console.error, so a real problem stays visible.
 *
 * The flag comes from the script options the plugin adds, or, when a page
 * loaded the script without them, from the endpoint answer that loadTexts()
 * stores. On a normal page the second path is the only one, because plugins of
 * the ajax group are imported by com_ajax and onBeforeRender() therefore does
 * not run. Traces before that answer arrives are lost, so the first lines of a
 * page load stay unprinted even with the option on.
 */
function formsDebug() {
    var enabled = false;

    try {
        enabled = !!(Joomla.getOptions('plg_ajax_joomlaajaxforms') || {}).debug;
    } catch (e) {
        enabled = false;
    }

    if (!enabled) {
        try {
            // JoomlaAjaxForms is a const declared below, so reading it before
            // that line would throw. Only calls after initialisation reach a
            // value here, every earlier one keeps the trace off.
            enabled = !!JoomlaAjaxForms.debug;
        } catch (e) {
            enabled = false;
        }
    }

    if (enabled && typeof console !== 'undefined' && typeof console.log === 'function') {
        console.log.apply(console, arguments);
    }
}

/**
 * Joomla AJAX Forms Handler
 * Converts standard Joomla forms to AJAX-powered forms
 */
const JoomlaAjaxForms = {
    /**
     * Configuration
     */
    config: {
        // option, plugin, format go in URL query to prevent Joomla SEF 301 redirect
        baseUrl: (function() {
            try {
                var paths = Joomla.getOptions('system.paths') || {};
                return (paths.root || '') + '/index.php?option=com_ajax&plugin=joomlaajaxforms&format=json';
            } catch (e) {
                return '/index.php?option=com_ajax&plugin=joomlaajaxforms&format=json';
            }
        })(),
        errorClass: 'alert alert-danger',
        successClass: 'alert alert-success',
        loadingClass: 'is-loading'
    },

    /**
     * Texts fetched from the endpoint when the page did not provide them.
     */
    texts: {},

    /**
     * State of the plugin option "Debug Output" as the endpoint reported it.
     * Only used when the page carries no script options, which is the normal
     * case on a live page. formsDebug() reads it.
     */
    debug: false,

    /**
     * Which forms the plugin options hand to AJAX, from the endpoint answer
     * (task "texts"). Empty until known.
     */
    enabled: {},

    /**
     * Whether the plugin handles this form. A form whose option is switched
     * off is submitted to com_users the normal way, so it keeps working.
     * Unknown counts as on, the state of a fresh installation.
     *
     * @param {string} name - login, registration, reset, remind or profile
     * @returns {boolean}
     */
    formEnabled: function(name) {
        var opts = {};

        try {
            opts = Joomla.getOptions('plg_ajax_joomlaajaxforms') || {};
        } catch (e) {
            opts = {};
        }

        var map = (opts.enabled && typeof opts.enabled === 'object') ? opts.enabled : JoomlaAjaxForms.enabled;

        return !(map && map[name] === false);
    },

    /**
     * The server answers "disabled" for a form whose option is switched off.
     * When the script did not know that yet (configuration still loading or
     * not loadable), it submits the form to com_users the normal way instead
     * of showing the message, and remembers the state for the page.
     *
     * @param {object} data - Unwrapped plugin answer
     * @param {HTMLFormElement} form - The form that was sent
     * @returns {boolean} True when the form was handed over
     */
    handOverIfDisabled: function(data, form) {
        if (!data || data.success || data.disabled !== true) {
            return false;
        }

        JoomlaAjaxForms.submitNatively(form);

        return true;
    },

    /**
     * Submit a form to com_users the normal way and remember that for the page.
     *
     * @param {HTMLFormElement} form - The form that was sent
     */
    submitNatively: function(form) {
        form.dataset.joomlaajaxformsNative = '1';

        // submit() sends no submit button. The core forms carry their task on
        // the button (for example name="task" value="profile.save"), so the
        // button that started the submission goes along as a hidden field.
        var submitter = form.joomlaajaxformsSubmitter;

        if (submitter && submitter.name && !submitter.disabled) {
            var carried = document.createElement('input');
            carried.type = 'hidden';
            carried.name = submitter.name;
            carried.value = submitter.value || '';
            form.appendChild(carried);
        }

        // The prototype method, because a field named "submit" shadows form.submit.
        HTMLFormElement.prototype.submit.call(form);
    },

    /**
     * Remember the button that started a submission, for handOverIfDisabled().
     *
     * @param {HTMLFormElement} form - The form
     * @param {SubmitEvent} e - The submit event
     */
    rememberSubmitter: function(form, e) {
        form.joomlaajaxformsSubmitter = (e && e.submitter) ? e.submitter : null;
    },

    /**
     * Fetch the translated texts once when the page loaded the script without
     * them (script options missing). Read-only request without a token.
     */
    loadTexts: function() {
        var opts = {};

        try {
            opts = Joomla.getOptions('plg_ajax_joomlaajaxforms') || {};
        } catch (e) {
            opts = {};
        }

        // Texts and the map of enabled forms are both needed. A template may
        // supply the texts without the map, so the map alone also triggers the
        // request.
        if (getFormsLang('ERROR_GENERIC') !== '' && opts.enabled && typeof opts.enabled === 'object') {
            return;
        }

        // POST like the other requests: a GET of the non-SEF com_ajax URL is
        // redirected by Joomla's router first.
        fetch(JoomlaAjaxForms.config.baseUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'Accept': 'application/json'
            },
            body: JoomlaAjaxForms.buildBaseParams('texts', '').toString()
        })
        .then(function(response) { return response.json(); })
        .then(function(rawData) {
            var data = JoomlaAjaxForms.unwrapResponse(rawData);

            if (data && data.success && data.data && typeof data.data === 'object' && getFormsLang('ERROR_GENERIC') === '') {
                JoomlaAjaxForms.texts = data.data;
            }

            if (data && data.success) {
                JoomlaAjaxForms.debug = !!data.debug;

                if (data.enabled && typeof data.enabled === 'object') {
                    JoomlaAjaxForms.enabled = data.enabled;
                }
            }
        })
        .catch(function(error) {
            formsDebug('[JoomlaAjaxForms] Texts could not be loaded:', error);
        });
    },

    /**
     * Build URLSearchParams with POST body parameters.
     * Only task and token go in POST body; option/plugin/format are in the URL
     * query string to prevent Joomla's SEF router from issuing a 301 redirect.
     */
    buildBaseParams: function(task, tokenName) {
        var params = new URLSearchParams();
        params.append('task', task);
        if (tokenName) {
            params.append(tokenName, '1');
        }
        return params;
    },

    /**
     * Unwrap com_ajax response to get plugin data
     * com_ajax wraps plugin results in data[] as JSON strings
     *
     * @param {object} response - The com_ajax response
     * @returns {object} - The unwrapped plugin response
     */
    unwrapResponse: function(response) {
        if (response.data && Array.isArray(response.data) && response.data.length > 0) {
            var item = response.data[0];
            // data[0] can be a JSON string or already an object
            if (typeof item === 'string') {
                try {
                    return JSON.parse(item);
                } catch (e) {
                    return { success: response.success, message: item };
                }
            }
            if (typeof item === 'object' && item !== null) {
                return item;
            }
        }
        return response;
    },

    /**
     * Initialize the handler
     */
    init: function() {
        document.addEventListener('DOMContentLoaded', function() {
            formsDebug('[JoomlaAjaxForms] Initializing...');
            JoomlaAjaxForms.loadTexts();
            JoomlaAjaxForms.initLoginForm();
            JoomlaAjaxForms.initRegistrationForm();
            JoomlaAjaxForms.initResetForm();
            JoomlaAjaxForms.initRemindForm();
            JoomlaAjaxForms.initProfileForm();
            JoomlaAjaxForms.relocateGuestFormMessages();
        });
    },

    /**
     * Move system messages into the guest order form's error container.
     * On the login page the regular login form uses AJAX (no system messages),
     * so any Joomla system messages must originate from the guest order form.
     * Uses a MutationObserver to catch alerts rendered after DOMContentLoaded.
     */
    relocateGuestFormMessages: function() {
        var guestError = document.getElementById('guest-login-error');
        if (!guestError) return;

        // A login form with a captcha is submitted natively (convertLoginForm), so a
        // system message may belong to it as well: leave the messages where Joomla put them.
        if (JoomlaAjaxForms.nativeLoginForm()) return;

        var smc = document.getElementById('system-message-container');
        if (!smc) return;

        function moveAlerts() {
            var alerts = smc.querySelectorAll('joomla-alert, .alert');
            if (!alerts.length) return false;

            var text = '';
            alerts.forEach(function(el) {
                if (text) { el.remove(); return; }
                // Joomla 5 <joomla-alert> renders:
                //   <div class="alert-heading">info</div>
                //   <div class="alert-wrapper">actual message</div>
                var wrapper = el.querySelector('.alert-wrapper, .alert-message');
                var msg = wrapper
                    ? wrapper.textContent.trim()
                    : el.textContent.trim().replace(/^(danger|error|warning|message|notice|info)\s*/i, '');
                if (msg) text = msg;
                el.remove();
            });

            if (text) {
                var errorSpan = guestError.querySelector('.error-message');
                if (errorSpan) {
                    errorSpan.textContent = text;
                }
                guestError.style.display = 'block';
            }
            return !!text;
        }

        // Try immediately (server-rendered alerts)
        if (moveAlerts()) return;

        // Watch for late-arriving alerts (Joomla may insert them asynchronously)
        var observer = new MutationObserver(function(mutations) {
            if (moveAlerts()) observer.disconnect();
        });
        observer.observe(smc, { childList: true, subtree: true });
        // Stop watching after 3 seconds
        setTimeout(function() { observer.disconnect(); }, 3000);
    },

    /**
     * Standard Joomla login form selectors
     */
    loginSelectors: [
        'form[action*="com_users"][action*="login"]',
        '.login form.form-validate',
        '#login-form',
        'form.mod-login'
    ],

    /**
     * Whether a login form of the page is submitted natively: it carries a captcha
     * or the template handed it over with data-joomlaajaxforms-native="1".
     *
     * @returns {boolean}
     */
    nativeLoginForm: function() {
        var forms = document.querySelectorAll(JoomlaAjaxForms.loginSelectors.join(', '));

        for (var i = 0; i < forms.length; i++) {
            if (forms[i].dataset.joomlaajaxformsNative === '1' || JoomlaAjaxForms.hasCaptcha(forms[i])) {
                return true;
            }
        }

        return false;
    },

    /**
     * Initialize login form
     */
    initLoginForm: function() {
        const selectors = JoomlaAjaxForms.loginSelectors;

        selectors.forEach(function(selector) {
            const forms = document.querySelectorAll(selector);
            forms.forEach(function(form) {
                // Skip logout forms that happen to match login selectors
                var taskInput = form.querySelector('input[name="task"]');
                if (taskInput && taskInput.value && taskInput.value.indexOf('logout') !== -1) {
                    return;
                }
                if (form.action && form.action.indexOf('logout') !== -1) {
                    return;
                }
                if (!form.dataset.ajaxInitialized) {
                    JoomlaAjaxForms.convertLoginForm(form);
                    form.dataset.ajaxInitialized = 'true';
                }
            });
        });
    },

    /**
     * Initialize registration form
     */
    initRegistrationForm: function() {
        const selectors = [
            'form[action*="com_users"][action*="registration"]',
            '.registration form.form-validate',
            '#member-registration'
        ];
        
        selectors.forEach(function(selector) {
            const forms = document.querySelectorAll(selector);
            forms.forEach(function(form) {
                if (!form.dataset.ajaxInitialized) {
                    JoomlaAjaxForms.convertRegistrationForm(form);
                    form.dataset.ajaxInitialized = 'true';
                }
            });
        });
    },

    /**
     * Selectors that find a com_users form, in the order they are tried.
     *
     * The form action is the weakest hook. Joomla writes the task only into the
     * action URL (`index.php?task=reset.request`); neither the reset nor the
     * remind form of the core carries a hidden task field. With SEF turned on
     * the routed address no longer contains the task, so `form[action*=...]`
     * stops matching, the form is never converted, and a visitor who enters a
     * valid address gets no answer at all.
     *
     * The first two entries match the form element itself, independently of its
     * surroundings and of the action: the class Joomla puts on the form
     * (`com-users-reset__form`) and `data-joomlaajaxforms`, which a template
     * override can set on markup of its own. Only then come the wrapper of the
     * core view and the action, which still covers a site without SEF.
     *
     * @param {string} view - "reset" or "remind"
     * @param {string} task - the com_users task of that view
     * @returns {string[]}
     */
    userFormSelectors: function(view, task) {
        return [
            'form[data-joomlaajaxforms="' + view + '"]',
            'form.com-users-' + view + '__form',
            '.com-users-' + view + ' form.form-validate',
            '.com-users-' + view + ' #user-registration',
            '.' + view + ' form.form-validate',
            '.' + view + ' #user-registration',
            'form[action*="' + task + '"]'
        ];
    },

    /**
     * The form of a com_users view, or null.
     *
     * Besides the selectors above a hidden task field is accepted, which a
     * template override may render instead of a class or a data attribute.
     *
     * @param {string} view - "reset" or "remind"
     * @param {string} task - the com_users task of that view
     * @returns {HTMLFormElement|null}
     */
    findUserForm: function(view, task) {
        const selectors = JoomlaAjaxForms.userFormSelectors(view, task);

        for (let i = 0; i < selectors.length; i++) {
            const found = document.querySelector(selectors[i]);

            if (found) {
                return found.tagName === 'FORM' ? found : (found.form || found.closest('form'));
            }
        }

        const taskInput = document.querySelector('input[name="task"][value="' + task + '"]');

        return taskInput ? taskInput.form : null;
    },

    /**
     * Initialize password reset form
     */
    initResetForm: function() {
        const form = JoomlaAjaxForms.findUserForm('reset', 'reset.request');
        formsDebug('[JoomlaAjaxForms] Reset form search:', form ? 'FOUND' : 'NOT FOUND');
        if (form && !form.dataset.ajaxInitialized) {
            formsDebug('[JoomlaAjaxForms] Converting reset form to AJAX');
            JoomlaAjaxForms.convertForm(form, 'reset', ['email']);
            form.dataset.ajaxInitialized = 'true';
        }
    },

    /**
     * Initialize username reminder form
     */
    initRemindForm: function() {
        const form = JoomlaAjaxForms.findUserForm('remind', 'remind.remind');
        formsDebug('[JoomlaAjaxForms] Remind form search:', form ? 'FOUND' : 'NOT FOUND');
        if (form && !form.dataset.ajaxInitialized) {
            formsDebug('[JoomlaAjaxForms] Converting remind form to AJAX');
            JoomlaAjaxForms.convertForm(form, 'remind', ['email']);
            form.dataset.ajaxInitialized = 'true';
        }
    },

    /**
     * Convert login form to AJAX
     *
     * @param {HTMLFormElement} form - The form element
     */
    convertLoginForm: function(form) {
        const messageContainer = JoomlaAjaxForms.createMessageContainer(form);

        form.addEventListener('submit', function(e) {
            // A login form with a captcha goes its normal way: the AJAX login, like the
            // login of com_users, checks no captcha, so the task the form names (for
            // example the captcha-checked login of a shop) must receive the answer itself.
            // `data-joomlaajaxforms-native="1"` lets a template hand a form over explicitly,
            // for example while its configured captcha cannot render.
            if (form.dataset.joomlaajaxformsNative === '1' || JoomlaAjaxForms.hasCaptcha(form)
                || !JoomlaAjaxForms.formEnabled('login')) {
                return;
            }

            JoomlaAjaxForms.rememberSubmitter(form, e);

            e.preventDefault();

            const formData = new FormData(form);
            
            // Get credentials - try different field name patterns
            const username = formData.get('username') || formData.get('jform[username]') || '';
            const password = formData.get('password') || formData.get('jform[password]') || '';
            const remember = formData.get('remember') || formData.get('jform[remember]') || '';
            const returnUrl = formData.get('return') || '';

            const tokenName = JoomlaAjaxForms.getTokenName(form);
            const body = JoomlaAjaxForms.buildBaseParams('login', tokenName);
            body.append('username', username);
            body.append('password', password);
            if (remember) body.append('remember', '1');
            if (returnUrl) body.append('return', returnUrl);

            const submitBtn = JoomlaAjaxForms.disableSubmit(form);
            messageContainer.style.display = 'none';

            fetch(JoomlaAjaxForms.config.baseUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString()
            })
            .then(function(response) {
                // Joomla answered with a redirect instead of the plugin's JSON.
                // After the login of an account that must reset its password
                // first, SiteApplication::login() redirects to the profile
                // edit page: the user is signed in and has to go there. The
                // browser opens the redirect target as a normal page.
                if (response.redirected) {
                    window.location.href = response.url;
                    return null;
                }

                return response.json();
            })
            .then(function(rawData) {
                if (rawData === null) {
                    return;
                }
                JoomlaAjaxForms.enableSubmit(submitBtn);
                var serverErrorMsg = JoomlaAjaxForms.extractAndClearMessages(rawData);
                JoomlaAjaxForms.clearSystemMessages();
                const data = JoomlaAjaxForms.unwrapResponse(rawData);
                if (JoomlaAjaxForms.handOverIfDisabled(data, form)) {
                    return;
                }

                if (data.success) {
                    JoomlaAjaxForms.showMessage(messageContainer, data.message, 'success');

                    // Redirect after successful login (or to MFA captive page)
                    var redirect = (data.data && data.data.redirect) || data.redirect;
                    if (redirect) {
                        setTimeout(function() {
                            window.location.href = redirect;
                        }, 1000);
                    } else {
                        setTimeout(function() {
                            window.location.reload();
                        }, 1000);
                    }
                } else {
                    var errorMsg = serverErrorMsg || JoomlaAjaxForms.getErrorMessage(data);
                    JoomlaAjaxForms.showMessage(messageContainer, errorMsg, 'error');
                }
            })
            .catch(function(error) {
                JoomlaAjaxForms.enableSubmit(submitBtn);
                JoomlaAjaxForms.showMessage(messageContainer, getFormsLang('ERROR_GENERIC'), 'error');
                console.error('JoomlaAjaxForms Error:', error);
            });
        });
    },

    /**
     * Whether the form carries a captcha (a widget or the captcha field of com_users).
     *
     * @param {HTMLFormElement} form - The form element
     * @returns {boolean}
     */
    hasCaptcha: function(form) {
        return !!form.querySelector(
            '[name="jform[captcha]"], [name="captcha"], [name="g-recaptcha-response"], [name="h-captcha-response"], ' +
            '[name="cf-turnstile-response"], .g-recaptcha, .h-captcha, .cf-turnstile, altcha-widget'
        );
    },

    /**
     * Renew the answer of the captcha widget of this form.
     *
     * Only the widget inside the form is reset, never the first widget of the
     * page, which may belong to another form. When its widget cannot be
     * identified, nothing is reset and false is returned, so the caller falls
     * back to the normal submission.
     *
     * @param {HTMLFormElement} form - The form element
     * @returns {boolean} true when the widget of this form was reset
     */
    resetCaptcha: function(form) {
        try {
            // reCAPTCHA v2: the answer field is g-recaptcha-response for widget 0
            // and g-recaptcha-response-N for widget N.
            var recaptcha = form.querySelector('textarea[name="g-recaptcha-response"]');
            if (recaptcha && window.grecaptcha && typeof window.grecaptcha.reset === 'function') {
                var match = /^g-recaptcha-response(?:-(\d+))?$/.exec(recaptcha.id || '');
                if (!match) {
                    return false;
                }
                window.grecaptcha.reset(match[1] ? parseInt(match[1], 10) : 0);
                return true;
            }

            // hCaptcha: the iframe of the widget carries its ID.
            var hcaptcha = form.querySelector('iframe[data-hcaptcha-widget-id]');
            if (hcaptcha && window.hcaptcha && typeof window.hcaptcha.reset === 'function') {
                window.hcaptcha.reset(hcaptcha.getAttribute('data-hcaptcha-widget-id'));
                return true;
            }

            // Turnstile: reset() accepts the container of the widget.
            var turnstile = form.querySelector('.cf-turnstile');
            if (turnstile && window.turnstile && typeof window.turnstile.reset === 'function') {
                window.turnstile.reset(turnstile);
                return true;
            }

            // ALTCHA (Joomla's proof-of-work captcha): the element resets itself and
            // fetches a new challenge, the used one is invalidated by the server.
            var altcha = form.querySelector('altcha-widget');
            if (altcha && typeof altcha.reset === 'function') {
                altcha.reset();
                return true;
            }
        } catch (error) {
            // A widget that cannot be reset is treated like no reset.
        }

        return false;
    },

    /**
     * Convert registration form to AJAX
     *
     * @param {HTMLFormElement} form - The form element
     */
    convertRegistrationForm: function(form) {
        const messageContainer = JoomlaAjaxForms.createMessageContainer(form);

        form.addEventListener('submit', function(e) {
            // A captcha whose answer cannot be renewed on this page: after a failed
            // attempt the form goes to com_users the normal way, which shows a new one.
            if (form.dataset.joomlaajaxformsNative === '1' || !JoomlaAjaxForms.formEnabled('registration')) {
                return;
            }

            JoomlaAjaxForms.rememberSubmitter(form, e);

            e.preventDefault();

            const formData = new FormData(form);
            
            // Get registration fields
            const name = formData.get('jform[name]') || formData.get('name') || '';
            const username = formData.get('jform[username]') || formData.get('username') || '';
            const email = formData.get('jform[email1]') || formData.get('email') || '';
            const email2 = formData.get('jform[email2]') || formData.get('email2') || email;
            const password = formData.get('jform[password1]') || formData.get('password') || '';
            const password2 = formData.get('jform[password2]') || formData.get('password2') || '';

            const tokenName = JoomlaAjaxForms.getTokenName(form);
            const body = JoomlaAjaxForms.buildBaseParams('register', tokenName);
            body.append('name', name);
            body.append('username', username);
            body.append('email', email);
            body.append('email2', email2);
            body.append('password', password);
            body.append('password2', password2);

            // Every further field goes along unchanged: the answer of a captcha
            // and the fields a plugin adds to the registration form (for example
            // the privacy consent). The server validates them with the
            // registration form of com_users.
            const handled = [
                'option', 'plugin', 'format', 'task', tokenName,
                'name', 'username', 'email', 'email2', 'password', 'password2',
                'jform[name]', 'jform[username]', 'jform[email1]', 'jform[email2]',
                'jform[password1]', 'jform[password2]'
            ];
            formData.forEach(function(value, key) {
                if (handled.indexOf(key) === -1 && typeof value === 'string') {
                    body.append(key, value);
                }
            });

            const submitBtn = JoomlaAjaxForms.disableSubmit(form);
            messageContainer.style.display = 'none';

            fetch(JoomlaAjaxForms.config.baseUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString()
            })
            .then(response => response.json())
            .then(function(rawData) {
                JoomlaAjaxForms.enableSubmit(submitBtn);
                var serverErrorMsg = JoomlaAjaxForms.extractAndClearMessages(rawData);
                JoomlaAjaxForms.clearSystemMessages();
                const data = JoomlaAjaxForms.unwrapResponse(rawData);
                if (JoomlaAjaxForms.handOverIfDisabled(data, form)) {
                    return;
                }

                if (data.success) {
                    JoomlaAjaxForms.showMessage(messageContainer, data.message, 'success');
                    form.reset();
                } else {
                    var errorMsg = serverErrorMsg || JoomlaAjaxForms.getErrorMessage(data);

                    // A captcha answer is used up by the attempt. Renew it, or let the
                    // next submission go to com_users when the captcha offers no reset.
                    if (JoomlaAjaxForms.hasCaptcha(form) && !JoomlaAjaxForms.resetCaptcha(form)) {
                        form.dataset.joomlaajaxformsNative = '1';
                    }
                    JoomlaAjaxForms.showMessage(messageContainer, errorMsg, 'error');
                }
            })
            .catch(function(error) {
                JoomlaAjaxForms.enableSubmit(submitBtn);
                JoomlaAjaxForms.showMessage(messageContainer, getFormsLang('ERROR_GENERIC'), 'error');
                console.error('JoomlaAjaxForms Error:', error);
            });
        });
    },

    /**
     * Convert a standard form to AJAX (for reset/remind)
     *
     * @param {HTMLFormElement} form - The form element
     * @param {string} task - The task name
     * @param {array} fields - Field names to send
     */
    convertForm: function(form, task, fields) {
        const messageContainer = JoomlaAjaxForms.createMessageContainer(form);

        // Remove form-validate class to prevent Joomla's validator from submitting
        form.classList.remove('form-validate');
        
        // Disable HTML5 validation
        form.setAttribute('novalidate', 'novalidate');
        
        // Use capture phase to intercept before other handlers
        form.addEventListener('submit', function(e) {
            // Switched off, or a captcha whose answer cannot be renewed on this
            // page after an attempt: com_users handles the form the normal way.
            if (form.dataset.joomlaajaxformsNative === '1' || !JoomlaAjaxForms.formEnabled(task)) {
                return;
            }

            JoomlaAjaxForms.rememberSubmitter(form, e);

            e.preventDefault();
            e.stopPropagation();
            e.stopImmediatePropagation();

            const formData = new FormData(form);
            const tokenName = JoomlaAjaxForms.getTokenName(form);
            const body = JoomlaAjaxForms.buildBaseParams(task, tokenName);
            const handled = ['option', 'plugin', 'format', 'task', tokenName];
            fields.forEach(function(field) {
                const value = formData.get('jform[' + field + ']') || formData.get(field) || '';
                body.append(field, value);
                handled.push(field, 'jform[' + field + ']');
            });

            // Every further field goes along unchanged, above all the answer of
            // the captcha of com_users. The server validates it with the form
            // of com_users.
            formData.forEach(function(value, key) {
                if (handled.indexOf(key) === -1 && typeof value === 'string') {
                    body.append(key, value);
                }
            });

            const submitBtn = JoomlaAjaxForms.disableSubmit(form);
            messageContainer.style.display = 'none';

            fetch(JoomlaAjaxForms.config.baseUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString()
            })
            .then(response => response.json())
            .then(function(rawData) {
                JoomlaAjaxForms.enableSubmit(submitBtn);
                var serverErrorMsg = JoomlaAjaxForms.extractAndClearMessages(rawData);
                JoomlaAjaxForms.clearSystemMessages();
                const data = JoomlaAjaxForms.unwrapResponse(rawData);
                if (JoomlaAjaxForms.handOverIfDisabled(data, form)) {
                    return;
                }

                // Empty data[] from com_ajax means plugin was not reached (token/session issue)
                if (rawData.data && Array.isArray(rawData.data) && rawData.data.length === 0) {
                    JoomlaAjaxForms.showMessage(messageContainer, getFormsLang('ERROR_GENERIC'), 'error');
                } else if (data.success) {
                    var msg = data.message || (data.data && data.data.message) || '';
                    JoomlaAjaxForms.showMessage(messageContainer, msg, 'success');
                    form.reset();
                } else {
                    var errorMsg = serverErrorMsg || JoomlaAjaxForms.getErrorMessage(data);
                    JoomlaAjaxForms.showMessage(messageContainer, errorMsg, 'error');
                }

                // A captcha answer is used up by the attempt. Renew it, or let the
                // next submission go to com_users when the captcha offers no reset.
                if (JoomlaAjaxForms.hasCaptcha(form) && !JoomlaAjaxForms.resetCaptcha(form)) {
                    form.dataset.joomlaajaxformsNative = '1';
                }
            })
            .catch(function(error) {
                JoomlaAjaxForms.enableSubmit(submitBtn);
                JoomlaAjaxForms.showMessage(messageContainer, getFormsLang('ERROR_GENERIC'), 'error');
                console.error('JoomlaAjaxForms Error:', error);
            });

            return false;
        }, true);
    },

    /**
     * Create message container for form
     *
     * @param {HTMLFormElement} form
     * @returns {HTMLElement}
     */
    createMessageContainer: function(form) {
        let container = form.querySelector('.ajax-message');
        if (!container) {
            container = document.createElement('div');
            container.className = 'ajax-message';
            container.style.display = 'none';
            form.insertBefore(container, form.firstChild);
        }
        return container;
    },

    /**
     * Get CSRF token name from form
     *
     * @param {HTMLFormElement} form
     * @returns {string}
     */
    getTokenName: function(form) {
        // Try standard token input
        const tokenInput = form.querySelector('input[name^="csrf.token"], input[name*="token"]');
        if (tokenInput) {
            return tokenInput.name;
        }

        // Find token from hidden inputs (32 char name with value 1)
        const hiddenInputs = form.querySelectorAll('input[type="hidden"]');
        for (let i = 0; i < hiddenInputs.length; i++) {
            const input = hiddenInputs[i];
            if (input.value === '1' && input.name.length === 32) {
                return input.name;
            }
        }

        return '';
    },

    /**
     * Disable submit button and return reference
     *
     * @param {HTMLFormElement} form
     * @returns {object}
     */
    disableSubmit: function(form) {
        const btn = form.querySelector('button[type="submit"], input[type="submit"]');
        if (!btn) return null;

        const originalText = btn.tagName === 'INPUT' ? btn.value : btn.textContent;
        btn.disabled = true;
        btn.classList.add(JoomlaAjaxForms.config.loadingClass);
        
        if (btn.tagName === 'INPUT') {
            btn.value = '...';
        } else {
            btn.textContent = '...';
        }

        return { element: btn, originalText: originalText };
    },

    /**
     * Re-enable submit button
     *
     * @param {object} btnData
     */
    enableSubmit: function(btnData) {
        if (!btnData || !btnData.element) return;

        const btn = btnData.element;
        btn.disabled = false;
        btn.classList.remove(JoomlaAjaxForms.config.loadingClass);
        
        if (btn.tagName === 'INPUT') {
            btn.value = btnData.originalText;
        } else {
            btn.textContent = btnData.originalText;
        }
    },

    /**
     * Extract error message from response
     *
     * @param {object} data
     * @returns {string}
     */
    getErrorMessage: function(data) {
        if (data.error && data.error.warning) {
            return data.error.warning;
        }
        if (data.message) {
            return data.message;
        }
        return getFormsLang('ERROR_GENERIC');
    },

    /**
     * Show message in container
     *
     * @param {HTMLElement} container
     * @param {string} message
     * @param {string} type - 'success' or 'error'
     */
    showMessage: function(container, message, type) {
        // No translated text available (neither from the server nor from the
        // page): show nothing rather than a text in another language. Clear the
        // container first, otherwise a message of an earlier request stays on
        // screen next to a result it does not belong to.
        if (!message) {
            container.className = 'ajax-message';
            container.innerHTML = '';
            container.style.display = 'none';
            return;
        }

        container.className = 'ajax-message ' + (type === 'success'
            ? JoomlaAjaxForms.config.successClass 
            : JoomlaAjaxForms.config.errorClass);
        container.innerHTML = '';
        var textNode = document.createElement('span');
        textNode.textContent = message || '';
        container.appendChild(textNode);
        var closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'close';
        var closeLabel = getFormsLang('CLOSE');
        if (closeLabel !== '') {
            closeBtn.setAttribute('aria-label', closeLabel);
        }
        closeBtn.innerHTML = '&times;';
        closeBtn.addEventListener('click', function() { container.remove(); });
        container.appendChild(closeBtn);
        container.style.display = 'block';
        container.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    },

    /**
     * Clear Joomla system messages from #system-message-container.
     * Prevents stale joomla-alert elements from showing alongside our AJAX messages.
     */
    clearSystemMessages: function() {
        var smc = document.getElementById('system-message-container');
        if (smc) {
            smc.querySelectorAll('joomla-alert, .alert').forEach(function(el) { el.remove(); });
        }
    },

    /**
     * Extract error messages from Joomla's messages object and delete it
     * from the response to prevent Joomla core from rendering them as
     * joomla-alert elements (which can show the type as text prefix).
     *
     * @param {object} rawData - Raw com_ajax response
     * @returns {string} First error message found, or empty string
     */
    extractAndClearMessages: function(rawData) {
        var msg = '';
        if (rawData && rawData.messages) {
            ['danger', 'error', 'warning'].forEach(function(type) {
                var arr = rawData.messages[type];
                if (!msg && arr && Array.isArray(arr) && arr.length) {
                    msg = arr[0];
                }
            });
            delete rawData.messages;
        }
        return msg;
    },

    /**
     * Logout via AJAX
     *
     * @param {string} returnUrl - Optional return URL (base64 encoded)
     * @returns {Promise}
     */
    logout: function(returnUrl) {
        // Get token from page
        let tokenName = '';
        const tokenInput = document.querySelector('input[type="hidden"][value="1"]');
        if (tokenInput && tokenInput.name.length === 32) {
            tokenName = tokenInput.name;
        }

        const body = JoomlaAjaxForms.buildBaseParams('logout', tokenName);
        if (returnUrl) {
            body.append('return', returnUrl);
        }

        return fetch(JoomlaAjaxForms.config.baseUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        })
        .then(function(response) {
            // Joomla redirected the request instead of letting the endpoint
            // answer, above all for an account with a forced password reset,
            // which may only use com_users. Nothing was done, so the logout
            // goes to com_users the normal way (task user.logout with the token).
            if (response.redirected && tokenName) {
                var root = '';
                try {
                    root = (Joomla.getOptions('system.paths') || {}).root || '';
                } catch (e) {
                    root = '';
                }

                var params = new URLSearchParams();
                params.append('option', 'com_users');
                params.append('task', 'user.logout');
                params.append(tokenName, '1');
                if (returnUrl) {
                    params.append('return', returnUrl);
                }

                window.location.href = root + '/index.php?' + params.toString();

                return { success: true, handedOver: true };
            }

            return response.json();
        })
        .then(function(rawData) {
            if (rawData && rawData.handedOver === true) {
                return rawData;
            }
            const data = JoomlaAjaxForms.unwrapResponse(rawData);
            if (data.success && data.data && data.data.redirect) {
                window.location.href = data.data.redirect;
            } else if (data.success) {
                window.location.reload();
            }
            return data;
        });
    },
    /**
     * Remove item from J2Store cart via AJAX
     *
     * @param {number} cartitemId - Cart item ID to remove
     * @param {Element} clickedElement - The clicked element (for visual feedback)
     * @param {Function} callback - Callback(error, data)
     */
    removeCartItem: function(cartitemId, clickedElement, callback) {
        var tokenName = '';
        var tokenInput = document.querySelector('input[type="hidden"][value="1"]');
        if (tokenInput && tokenInput.name.length === 32) {
            tokenName = tokenInput.name;
        }

        var body = JoomlaAjaxForms.buildBaseParams('removeCartItem', tokenName);
        body.append('cartitem_id', cartitemId);

        // Visual feedback: fade out the item
        var cartItem = clickedElement ? clickedElement.closest('.cartitems') : null;
        if (cartItem) {
            cartItem.style.opacity = '0.5';
        }

        fetch(JoomlaAjaxForms.config.baseUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        })
        .then(function(response) { return response.json(); })
        .then(function(rawData) {
            var data = JoomlaAjaxForms.unwrapResponse(rawData);
            if (data.success) {
                // Remove the item from DOM
                if (cartItem) {
                    cartItem.remove();
                }
                // Update cart count badge
                var countBadges = document.querySelectorAll('.cart-item-count');
                countBadges.forEach(function(badge) {
                    if (data.data && typeof data.data.cartCount !== 'undefined') {
                        badge.textContent = data.data.cartCount;
                        if (data.data.cartCount === 0) {
                            badge.style.display = 'none';
                        }
                    }
                });
                // Update subtotal — hide when total is unavailable (cartTotal === '0.00')
                if (data.data && typeof data.data.cartTotal !== 'undefined') {
                    var subtotal = document.querySelector('.top-subtotal span');
                    if (subtotal) {
                        if (data.data.cartTotal === '0.00') {
                            subtotal.closest('.top-subtotal') && (subtotal.closest('.top-subtotal').style.display = 'none');
                        } else {
                            subtotal.innerHTML = data.data.cartTotal;
                        }
                    }
                }
                if (callback) callback(null, data);
            } else {
                if (cartItem) cartItem.style.opacity = '1';
                if (callback) callback(data.message || getFormsLang('ERROR_GENERIC'), null);
            }
        })
        .catch(function(error) {
            if (cartItem) cartItem.style.opacity = '1';
            if (callback) callback(error, null);
        });
    },

    /**
     * Initialize profile edit form
     */
    initProfileForm: function() {
        var selectors = [
            '#member-profile',
            '.profile-edit form.form-validate',
            'form[action*="profile.save"]'
        ];

        selectors.forEach(function(selector) {
            var forms = document.querySelectorAll(selector);
            forms.forEach(function(form) {
                if (!form.dataset.ajaxInitialized) {
                    formsDebug('[JoomlaAjaxForms] Converting profile form to AJAX');
                    // Prevent Joomla's form validator from submitting normally
                    form.classList.remove('form-validate');
                    form.setAttribute('novalidate', 'novalidate');
                    form.addEventListener('submit', function(e) {
                        if (!JoomlaAjaxForms.formEnabled('profile')) {
                            return;
                        }

                        JoomlaAjaxForms.rememberSubmitter(form, e);

                        e.preventDefault();
                        e.stopPropagation();
                        JoomlaAjaxForms.saveProfile(form);
                    });
                    form.dataset.ajaxInitialized = 'true';
                }
            });
        });
    },

    /**
     * Make sure a profile form handed to com_users carries its task.
     *
     * The core form carries the task on its submit button (task=profile.save),
     * which submitNatively() sends along. Without that button, for example when
     * saveProfile() is called through the API without a submit event, the task
     * is added as a hidden field, so com_users saves instead of only showing
     * the form again.
     *
     * @param {HTMLFormElement} form - The profile form
     */
    ensureProfileTask: function(form) {
        var submitter = form.joomlaajaxformsSubmitter;
        var carriesTask = !!(submitter && submitter.name === 'task' && !submitter.disabled)
            || Array.prototype.some.call(form.elements, function(el) {
                return el.name === 'task' && !el.disabled && el.type !== 'submit' && el.type !== 'button';
            });

        if (!carriesTask) {
            var task = document.createElement('input');
            task.type = 'hidden';
            task.name = 'task';
            task.value = 'profile.save';
            form.appendChild(task);
        }
    },

    /**
     * Save user profile via AJAX
     *
     * @param {HTMLFormElement} form - The profile form
     */
    saveProfile: function(form) {
        var tokenName = JoomlaAjaxForms.getTokenName(form);
        var body = JoomlaAjaxForms.buildBaseParams('saveProfile', tokenName);

        // Collect all form fields
        var formData = new FormData(form);
        formData.forEach(function(value, key) {
            if (key !== 'option' && key !== 'plugin' && key !== 'format' && key !== 'task'
                && key !== 'profile_rendered_fields[]' && key !== 'profile_rendered_plugin_fields[]') {
                body.append(key, value);
            }
        });

        // The custom fields this form rendered: only these may be saved as
        // cleared when they are missing from the request (all checkboxes
        // unticked). A partial form keeps the values it does not show. A disabled
        // control is not submitted by the browser and cannot be edited, so it is
        // not counted as rendered either.
        var rendered = [];
        Array.prototype.forEach.call(form.elements, function(el) {
            var match = /^jform\[com_fields\]\[([^\]]+)\]/.exec(el.name || '');

            if (match && !el.disabled && !(el.matches && el.matches(':disabled')) && rendered.indexOf(match[1]) === -1) {
                rendered.push(match[1]);
            }
        });
        rendered.forEach(function(name) {
            body.append('profile_rendered_fields[]', name);
        });

        // The same for the fields profile plugins add in a group of their own
        // (for example jform[profile][address1] of the User - Profile plugin),
        // as "group.name". The server validates a rendered field and leaves an
        // unrendered one out, so its stored value stays.
        var renderedPlugin = [];
        Array.prototype.forEach.call(form.elements, function(el) {
            var match = /^jform((?:\[[^\]]*\])+)$/.exec(el.name || '');

            if (!match || el.disabled || (el.matches && el.matches(':disabled'))) {
                return;
            }

            var keys = match[1].slice(1, -1).split('][');

            if (keys[keys.length - 1] === '') {
                keys.pop();
            }

            if (keys.length < 2 || keys[0] === 'com_fields') {
                return;
            }

            var key = keys.join('.');

            if (renderedPlugin.indexOf(key) === -1) {
                renderedPlugin.push(key);
            }
        });
        renderedPlugin.forEach(function(key) {
            body.append('profile_rendered_plugin_fields[]', key);
        });

        var messageContainer = form.querySelector('.ajax-message') || JoomlaAjaxForms.createMessageContainer(form);
        var submitBtn = JoomlaAjaxForms.disableSubmit(form);
        messageContainer.style.display = 'none';

        fetch(JoomlaAjaxForms.config.baseUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        })
        .then(function(response) {
            // Joomla redirects a request it does not let through to the
            // endpoint, above all every request of a signed-in user who must
            // reset the password first (forced password reset): only the
            // profile save of com_users is allowed then. fetch() follows the
            // redirect and receives the HTML of the profile page, so nothing
            // was saved. The form then goes to com_users the normal way
            // (task profile.save), which applies the same rules.
            if (response.redirected) {
                return null;
            }

            return response.json();
        })
        .then(function(rawData) {
            JoomlaAjaxForms.enableSubmit(submitBtn);
            if (rawData === null) {
                JoomlaAjaxForms.ensureProfileTask(form);
                JoomlaAjaxForms.submitNatively(form);
                return;
            }
                var serverErrorMsg = JoomlaAjaxForms.extractAndClearMessages(rawData);
                JoomlaAjaxForms.clearSystemMessages();
            var data = JoomlaAjaxForms.unwrapResponse(rawData);
            // A switched-off profile save is handed to com_users as well, and
            // needs the same task when saveProfile() was called through the API.
            if (data && !data.success && data.disabled === true) {
                JoomlaAjaxForms.ensureProfileTask(form);
            }
            if (JoomlaAjaxForms.handOverIfDisabled(data, form)) {
                return;
            }
            if (data.success) {
                var msg = data.message || getFormsLang('PROFILE_SAVED');
                JoomlaAjaxForms.showMessage(messageContainer, msg, 'success');
            } else {
                JoomlaAjaxForms.showMessage(messageContainer, JoomlaAjaxForms.getErrorMessage(data), 'error');
            }
        })
        .catch(function(error) {
            console.error('[JoomlaAjaxForms] Profile save error:', error);
            JoomlaAjaxForms.enableSubmit(submitBtn);
            JoomlaAjaxForms.showMessage(messageContainer, getFormsLang('ERROR_GENERIC'), 'error');
        });
    }
};

// Initialize
JoomlaAjaxForms.init();
