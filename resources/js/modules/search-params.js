// Helpers for reading/stripping the query string.
//
// Used by execute-filters.js to rebuild the address bar URL
// before pushing it with history.replaceState().

export function getURLWithoutSearchParams() {
    return window.location.href.replace(window.location.search, '');
}
