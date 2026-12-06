
import * as toggle from './modules/toggle'
import * as modal from './modules/modal'
import * as toast from './modules/toast'
import * as ajaxPost from './modules/ajax-post.js'
import * as formSubmit from './modules/form-submit.js'
import * as sidePanel from './modules/side-panel.js'
import * as formControls from './modules/form-controls.js'
import * as header from './modules/header.js'
import * as marketingNav from './modules/marketing-nav.js'
import * as smartSelect from './modules/smart-select.js'
import * as avatar from './modules/avatar.js'
import * as inlineEdit from './modules/inline-edit.js'
import * as whatsappSignup from './modules/whatsapp-signup.js'
import * as pollSlot from './modules/poll-slot.js'
import * as executeFilters from './modules/execute-filters.js'
import * as sectionNav from './modules/section-nav.js'
import * as autoSubmit from './modules/auto-submit.js'
import * as copyText from './modules/copy-text.js'
import * as whatsappLogin from './modules/whatsapp-login.js'
import * as companyPicker from './modules/company-picker.js'
import * as stepProgress from './modules/step-progress.js'
import * as mask from './modules/mask.js'
import * as checkAll from './modules/check-all.js'
import * as followUpQueue from './modules/follow-up-queue.js'
import * as historyLink from './modules/history-link.js'
import * as agendaEntry from './modules/agenda-entry.js'
import * as agendaLanes from './modules/agenda-lanes.js'
import * as customerPalette from './modules/customer-palette.js'
import * as customerIdentity from './modules/customer-identity.js'

import.meta.glob([
    '../img/**',
])

window.globalModules = {
    "toggle"       : toggle,
    "formSubmit"   : formSubmit,
    "sidePanel"    : sidePanel,
    "formControls"  : formControls,
    "header"        : header,
    "marketingNav"  : marketingNav,
    "smartSelect"   : smartSelect,
    "avatar"        : avatar,
    "inlineEdit"    : inlineEdit,
    "whatsappSignup": whatsappSignup,
    "pollSlot"      : pollSlot,
    "executeFilters": executeFilters,
    "sectionNav"    : sectionNav,
    "autoSubmit"    : autoSubmit,
    "copyText"      : copyText,
    "whatsappLogin" : whatsappLogin,
    "companyPicker" : companyPicker,
    "stepProgress"  : stepProgress,
    "mask"          : mask,
    "checkAll"      : checkAll,
    "followUpQueue" : followUpQueue,
    "historyLink"   : historyLink,
    "agendaEntry"   : agendaEntry,
    "agendaLanes"   : agendaLanes,
    "customerPalette": customerPalette,
    "customerIdentity": customerIdentity,
}

/*------------------------------------------------
    Triggers after document load
-------------------------------------------------*/
document.addEventListener('DOMContentLoaded', () => {
    initAllModules()

    if (document.keyboardShortcutEventAdded !== true) {
        let ignoreKeys = ['ArrowUp', 'ArrowRight', 'ArrowDown', 'ArrowLeft', 'Alt', 'Shift', 'Meta']
        document.addEventListener('keydown', (event) => {
            if (ignoreKeys.indexOf(event.key) <= -1 && event.ctrlKey && event.key === 'b') {
                // some action / click / etc
            }

            if (ignoreKeys.indexOf(event.key) <= -1 && event.key === 'Escape') {
                // some action / click / etc
                // Example: Modal.close('main-modal')
            }
        }, {once: false})
        document.keyboardShortcutEventAdded = true
    }
})

/*------------------------------------------------
    Make the initAllModules method global
-------------------------------------------------*/
window.initAllModules = () => {
    Object.entries(globalModules).forEach(([moduleName, module]) => {
        module.init()
    })
}

/*------------------------------------------------
    Init only specific modules
-------------------------------------------------*/
window.initListOfModules = (listOfModulesToInit) => {
    listOfModulesToInit.forEach((module) => {
        globalModules[module].init()
    })
}
