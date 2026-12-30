import { Controller } from '@hotwired/stimulus'
import { createDebugLogger } from '../debug.js'

/**
 * IFRAME-04 — Mollie Components inline card entry.
 *
 * Mollie's hosted checkout page cannot be framed (X-Frame-Options: DENY), but Mollie *Components*
 * — card fields served from js.mollie.com — are designed to be embedded. This controller mounts
 * those fields on the order page, and on "Place order" tokenizes the card
 * (`mollie.createToken()`) and hands the single-use token to the server via a hidden field
 * (`mollieCardToken`); the server then creates a `creditcard` payment with that token. Card data
 * never touches the shop DOM — it lives inside Mollie's iframes.
 *
 * The customer picks a specific Mollie method from a radio list (name="mollieMethod"). When the
 * chosen method is "creditcard" this controller mounts the inline card fields and tokenizes on
 * submit; for any other method it stays out of the way and the order form submits with the chosen
 * method (mollieMethod radio is form-associated), redirecting to Mollie's hosted page for it.
 *
 * Usage (see page/checkout/order.html.twig Mollie branch):
 *   <div data-controller="mollie-components" data-mollie-components-profile-id-value="pfl_…" …>
 *     <input type="radio" name="mollieMethod" value="creditcard" form="orderConfirmAgbBottom"
 *            data-action="change->mollie-components#flowChanged">
 *     <div data-mollie-components-target="fields"> … card field mount points … </div>
 *     <input type="hidden" name="mollieCardToken" data-mollie-components-target="token">
 *   </div>
 */
const MOLLIE_JS = 'https://js.mollie.com/v1/mollie.js'

const FIELDS = ['cardNumber', 'cardHolder', 'expiryDate', 'verificationCode']

export default class extends Controller {
  static targets = ['cardNumber', 'cardHolder', 'expiryDate', 'verificationCode', 'error', 'token', 'fields']
  static values = {
    profileId: String,
    testmode: { type: Boolean, default: false },
    locale: { type: String, default: 'en_US' },
    // Id of the core order form the "Order now" button submits (index.php?cl=order&fnc=execute).
    formId: { type: String, default: 'orderConfirmAgbBottom' },
    debug: { type: Boolean, default: false },
    // MOL-41: shown under a card field Mollie refused without a message of its own (e.g. left empty).
    fieldMessage: { type: String, default: 'Please check this field.' },
  }

  connect() {
    this._debug = createDebugLogger(() => this.debugValue)
    this._components = {}
    this._fieldState = {}
    this._mounting = null
    this._inFlight = false
    this._orderButton = null
    // MOL-18: browser back from Mollie restores this page from the bfcache with its JS state
    // intact - the order button must unlock again or the shopper cannot order at all.
    this._onPageShow = (event) => {
      if (event.persisted) {
        this._releaseOrderButton()
      }
    }
    window.addEventListener('pageshow', this._onPageShow)
    this._cardMode = this._readCardMode()
    this._syncMode()
    this._debug('Mollie Components controller connected', { cardMode: this._cardMode })
  }

  /**
   * Take the mounted components down with the controller.
   *
   * Without this, a host that is removed or replaced (OPC swaps the checkout
   * footer's content on every payment-method change) leaves its components
   * registered inside Mollie's library while their DOM is gone. The library then
   * dereferences them on the next focus, blur or keystroke —
   * "Cannot read properties of undefined (reading 'isLoaded' / 'setLabel' /
   * 'touched' / 'focusInput')" — and the card fields cannot be filled in at all.
   */
  disconnect() {
    window.removeEventListener('pageshow', this._onPageShow)
    for (const [name, component] of Object.entries(this._components || {})) {
      if (component && typeof component.unmount === 'function') {
        try {
          component.unmount()
        } catch (e) {
          /* already gone */
        }
      }
      this._debug('Mollie component unmounted', { name })
    }
    this._clearFieldMarks()
    this._components = {}
    this._fieldState = {}
    this._mollie = null
    this._mounting = null
  }

  /** data-action: change->mollie-components#flowChanged on the method radios. */
  flowChanged() {
    this._cardMode = this._readCardMode()
    this._syncMode()
  }

  /** Card mode = the selected Mollie method is "creditcard" (inline Components). */
  _readCardMode() {
    const checked = document.querySelector('input[name="mollieMethod"]:checked')
    return !!checked && checked.value === 'creditcard'
  }

  _syncMode() {
    if (this.hasFieldsTarget) {
      this.fieldsTarget.style.display = this._cardMode ? '' : 'none'
    }
    if (this._cardMode) {
      this._ensureMounted()
    }
  }

  _ensureMounted() {
    // Re-entrancy guard. This method is async and only assigns `_mollie` after
    // awaiting Mollie.js, so two calls in quick succession — connect() through
    // _syncMode(), plus any flowChanged() — both used to pass the `_mollie`
    // check and each mounted a FULL set of components. The extra set is detached
    // from the DOM, so a per-container iframe count still reads 1, while Mollie's
    // library keeps it registered and throws on the first interaction.
    if (this._mounting) {
      return this._mounting
    }

    this._mounting = this._mount().finally(() => {
      this._mounting = null
    })

    return this._mounting
  }

  async _mount() {
    if (this._mollie) {
      return
    }
    if (!this.profileIdValue) {
      this._debug('no profile id configured — cannot mount Mollie Components')
      return
    }
    await this._loadMollieJs()
    if (!window.Mollie) {
      this._showError('Mollie.js is unavailable')
      return
    }
    this._mollie = window.Mollie(this.profileIdValue, {
      locale: this.localeValue,
      testmode: this.testmodeValue,
    })
    for (const name of FIELDS) {
      const mount = this[`${name}Target`] ? this[`${name}Target`] : null
      if (!mount) {
        continue
      }
      const component = this._mollie.createComponent(name)
      component.mount(mount)
      component.addEventListener('change', (event) => this._fieldChanged(name, event))
      this._components[name] = component
    }
    this._debug('Mollie Components mounted', Object.keys(this._components))
  }

  /**
   * data-action: click->mollie-components#placeOrder on the order button.
   * Redirect flow → submit the core order form as-is. Card flow → tokenize the card, put the
   * token on the hidden field, then submit the same form (server creates the creditcard payment).
   */
  async placeOrder(event) {
    if (event) {
      event.preventDefault()
    }
    // MOL-18: one submission per click burst. The server rejoins an attempt already in flight,
    // so this is UX - the button locks and shows a loading state until the browser has left.
    if (this._inFlight) {
      this._debug('order submission already in flight — click ignored')
      return
    }
    const form = document.getElementById(this.formIdValue)
    if (!form) {
      this._showError('Order form not found.')
      return
    }
    this._lockOrderButton(event ? event.currentTarget : null)

    if (!this._cardMode) {
      this._submit(form)
      return
    }

    this._clearError()
    if (!this._mollie) {
      await this._ensureMounted()
    }
    if (!this._mollie) {
      this._showError('Card form is not ready. Please try again.')
      this._releaseOrderButton()
      return
    }

    try {
      const { token, error } = await this._mollie.createToken()
      if (error) {
        // MOL-41: mark every field Mollie did not accept; the summary stays below them.
        this._markRefusedFields()
        this._showError(error.message || 'Please check your card details.')
        this._releaseOrderButton()
        return
      }
      if (this.hasTokenTarget) {
        this.tokenTarget.value = token
      }
      this._debug('card tokenized — submitting order')
      this._submit(form)
    } catch (err) {
      this._debug('createToken failed', err)
      this._showError('Could not process the card. Please try again.')
      this._releaseOrderButton()
    }
  }

  _lockOrderButton(button) {
    this._inFlight = true
    this._orderButton = button instanceof HTMLButtonElement ? button : null
    if (this._orderButton) {
      this._orderButton.disabled = true
      this._orderButton.classList.add('is-loading')
    }
  }

  /** Released only when the submission did not leave the page: tokenisation failed, or bfcache restore. */
  _releaseOrderButton() {
    this._inFlight = false
    if (this._orderButton) {
      this._orderButton.disabled = false
      this._orderButton.classList.remove('is-loading')
    }
  }

  _submit(form) {
    form.requestSubmit ? form.requestSubmit() : form.submit()
  }

  /**
   * MOL-41: keep the last `change` state of each card field ({ error, touched, valid, dirty }) and
   * show its error under that field. It used to go into the one shared box, where the last field
   * won and any valid keystroke elsewhere wiped it, so nothing pointed at the field to fix.
   */
  _fieldChanged(name, event) {
    const state = {
      error: event && typeof event.error === 'string' ? event.error : '',
      touched: Boolean(event && event.touched),
      valid: Boolean(event && event.valid),
    }
    this._fieldState[name] = state
    if (state.error && state.touched) {
      this._markField(name, state.error)
      return
    }
    this._unmarkField(name)
    if (state.valid && !this._anyFieldMarked()) {
      this._clearError()
    }
  }

  /** After createToken() refused: mark every mounted field Mollie has not reported valid. */
  _markRefusedFields() {
    for (const name of FIELDS) {
      if (!this._components[name]) {
        continue
      }
      const state = this._fieldState[name]
      if (state && state.valid) {
        continue
      }
      this._markField(name, (state && state.error) || this.fieldMessageValue)
    }
  }

  _fieldMount(name) {
    const has = `has${name.charAt(0).toUpperCase()}${name.slice(1)}Target`
    return this[has] ? this[`${name}Target`] : null
  }

  _markField(name, message) {
    const mount = this._fieldMount(name)
    if (!mount) {
      return
    }
    mount.classList.add('is-invalid')
    let feedback = this._feedbackFor(mount)
    if (!feedback) {
      feedback = document.createElement('div')
      feedback.className = 'invalid-feedback d-block'
      feedback.setAttribute('data-mollie-card-feedback', name)
      mount.insertAdjacentElement('afterend', feedback)
    }
    feedback.textContent = message
  }

  _unmarkField(name) {
    const mount = this._fieldMount(name)
    if (!mount) {
      return
    }
    mount.classList.remove('is-invalid')
    const feedback = this._feedbackFor(mount)
    if (feedback) {
      feedback.remove()
    }
  }

  _feedbackFor(mount) {
    const next = mount.nextElementSibling
    return next && next.hasAttribute('data-mollie-card-feedback') ? next : null
  }

  _anyFieldMarked() {
    return Boolean(this.element.querySelector('[data-mollie-card-feedback]'))
  }

  _clearFieldMarks() {
    for (const name of FIELDS) {
      this._unmarkField(name)
    }
  }

  _loadMollieJs() {
    return new Promise((resolve, reject) => {
      if (window.Mollie) { resolve(); return }
      const existing = document.querySelector(`script[src="${MOLLIE_JS}"]`)
      if (existing) {
        existing.addEventListener('load', () => resolve())
        existing.addEventListener('error', () => reject(new Error('Failed to load Mollie.js')))
        return
      }
      const script = document.createElement('script')
      script.src = MOLLIE_JS
      script.async = true
      script.onload = () => resolve()
      script.onerror = () => reject(new Error('Failed to load Mollie.js'))
      document.head.appendChild(script)
    })
  }

  _showError(message) {
    if (this.hasErrorTarget) {
      this.errorTarget.textContent = message
      this.errorTarget.style.display = 'block'
    }
  }

  _clearError() {
    if (this.hasErrorTarget) {
      this.errorTarget.textContent = ''
      this.errorTarget.style.display = 'none'
    }
  }
}
