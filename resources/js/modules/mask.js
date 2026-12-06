/*------------------------------------------------
    Input masks — `data-ak-mask="phone"` on an <input>.

    Presets:

      phone     (20) 99999-8888, or (20) 3333-4444 until an eleventh digit
      whatsapp  +55 (20) 99999-8888 — the country code stays, because the
                column is matched against Meta's numbers; anything longer
                than a Brazilian number is left as `+` and its digits, never
                cut short
      cpf       123.456.789-09
      cnpj      12.345.678/0001-90, and 12.ABC.345/01DE-35: Receita Federal's
                alphanumeric CNPJ (issued since 2026) may carry letters in its
                first twelve positions, so those take a letter or a digit —
                only the two check digits are numeric. Same rule as
                App\Support\Cnpj, which refusing letters would contradict.
      document  CPF until a twelfth character or a letter, CNPJ from then on
      cep       01310-100
      date      31/12/2026  (a text field — a native `type="date"` has its
                own picker and sends Y-m-d, and is never masked)
      time      14:30
      money     1.234,56 — fills from the right, like a till

    Anything else containing a `9` or an `A` is a pattern of its own: `9` is a
    digit, `A` a letter or a digit (uppercased), every other character is
    printed as it is (`data-ak-mask="9999 9999"`).

    The mask only shapes what is on the screen. The server strips punctuation
    wherever it matters (`PhoneNumber::normalize`, `Cnpj::format`), so a value
    typed without a mask, pasted, or sent by an older page arrives the same.

    Written here rather than taken from a package: these few shapes are all
    the app needs, and the one package-based version (imask) sat in the repo
    unimported, with the package never installed.

    Pure event delegation — registered once at module load; `init()` only
    formats values the server rendered.
-------------------------------------------------*/

const CNPJ = 'AA.AAA.AAA/AAAA-99'

const PRESETS = {
    phone: (d) => (d.length > 10 ? '(99) 99999-9999' : '(99) 9999-9999'),
    whatsapp: (d) => {
        if (d.length > 13) return null
        return d.length > 12 ? '+99 (99) 99999-9999' : '+99 (99) 9999-9999'
    },
    cpf: () => '999.999.999-99',
    cnpj: () => CNPJ,
    document: (d) => (d.length > 11 || /[A-Z]/.test(d) ? CNPJ : '999.999.999-99'),
    cep: () => '99999-999',
    date: () => '99/99/9999',
    time: () => '99:99',
}

// How many digits a preset can hold before the overflow rule applies.
const LIMITS = {whatsapp: 15}

const digitsOf = (value) => String(value ?? '').replace(/\D/g, '')

// Masks whose slots can hold a letter. Everything else keeps digits only.
const takesLetters = (mask) => mask === 'cnpj' || mask === 'document'
    || (!(mask in PRESETS) && mask !== 'money' && mask.includes('A'))

// What the person actually typed, stripped of the mask's punctuation.
const rawOf = (value, mask) => (takesLetters(mask)
    ? String(value ?? '').replace(/[^0-9a-z]/gi, '').toUpperCase()
    : digitsOf(value))

const isRaw = (char, mask) => (takesLetters(mask) ? /[0-9a-z]/i : /\d/).test(char)

function byPattern(raw, pattern) {
    let out = ''
    let i = 0
    let filled = 0
    const slots = [...pattern].filter((token) => token === '9' || token === 'A').length

    for (const token of pattern) {
        if (token === '9' || token === 'A') {
            // A letter offered to a digit slot (a CNPJ's check digits) is
            // dropped rather than printed.
            while (token === '9' && i < raw.length && !/\d/.test(raw[i])) i++
            if (i >= raw.length) break

            out += raw[i++]
            filled++
        } else {
            out += token
        }
    }

    // While the value is incomplete, a literal shows only once something
    // follows it — "(1", not "(1) ". A finished value keeps a pattern's own
    // suffix ("99%").
    return filled < slots ? out.replace(/[^0-9A-Za-z]+$/, '') : out
}

function money(digits) {
    const trimmed = digits.replace(/^0+(?=\d)/, '')
    if (trimmed === '') return ''

    const cents = trimmed.padStart(3, '0')
    const whole = cents.slice(0, -2).replace(/\B(?=(\d{3})+(?!\d))/g, '.')

    return `${whole},${cents.slice(-2)}`
}

/**
 * The value as the mask shows it. Exported for x-forms.inline-edit, which
 * has to show the stored value the way the field will.
 */
export function format(value, mask) {
    if (!mask) return String(value ?? '')

    const raw = rawOf(value, mask)

    if (mask === 'money') return money(raw)

    const preset = PRESETS[mask]

    if (preset) {
        const capped = raw.slice(0, LIMITS[mask] ?? 32)
        const pattern = preset(capped)

        return pattern === null ? `+${capped}` : byPattern(capped, pattern)
    }

    return byPattern(raw, mask)
}

// Where the caret goes after reformatting: just past the same number of typed
// characters it was past before, so typing in the middle of a number does not
// throw the cursor to the end.
function caretAfter(formatted, count, mask) {
    if (count === 0) return 0

    let seen = 0
    for (let i = 0; i < formatted.length; i++) {
        if (isRaw(formatted[i], mask) && ++seen === count) return i + 1
    }

    return formatted.length
}

function apply(input, value, typedBeforeCaret) {
    const mask = input.dataset.akMask
    const formatted = format(value, mask)

    input.value = formatted

    if (document.activeElement !== input) return

    // A till fills from the right: the caret belongs at the end.
    const at = mask === 'money' ? formatted.length : caretAfter(formatted, typedBeforeCaret, mask)
    input.setSelectionRange(at, at)
}

document.addEventListener('input', (e) => {
    const input = e.target
    if (!(input instanceof HTMLInputElement) || !input.dataset.akMask) return

    const mask = input.dataset.akMask
    const before = rawOf(input.value.slice(0, input.selectionStart ?? input.value.length), mask).length
    apply(input, input.value, before)
})

// Backspace or Delete next to a literal — the "-" in 99999-8888 — removes the
// digit beyond it. Otherwise the browser deletes the "-", the mask puts it
// straight back, and the key appears to do nothing.
document.addEventListener('beforeinput', (e) => {
    const input = e.target
    if (!(input instanceof HTMLInputElement) || !input.dataset.akMask) return
    if (input.selectionStart !== input.selectionEnd) return

    const back = e.inputType === 'deleteContentBackward'
    const forward = e.inputType === 'deleteContentForward'
    if (!back && !forward) return

    const mask = input.dataset.akMask
    const at = input.selectionStart
    const neighbour = back ? input.value[at - 1] : input.value[at]
    if (neighbour === undefined || isRaw(neighbour, mask)) return

    e.preventDefault()

    const raw = rawOf(input.value, mask)
    const before = rawOf(input.value.slice(0, at), mask).length
    const remove = back ? before - 1 : before
    if (remove < 0 || remove >= raw.length) return

    apply(input, raw.slice(0, remove) + raw.slice(remove + 1), remove)
})

// A CNPJ may carry letters now, so it keeps the full keyboard.
const KEYPADS = {phone: 'tel', whatsapp: 'tel', money: 'decimal', cnpj: 'text', document: 'text'}

export function init() {
    document.querySelectorAll('input[data-ak-mask]').forEach((input) => {
        if (!input.hasAttribute('inputmode')) {
            input.setAttribute('inputmode', KEYPADS[input.dataset.akMask] ?? 'numeric')
        }

        // What the server rendered is the raw value (digits, for a phone). Not
        // while somebody is typing in it: that would move their caret.
        if (input.value && document.activeElement !== input) {
            input.value = format(input.value, input.dataset.akMask)
        }
    })
}
