// For screens where nobody is signed in any more: what was said to the assistant in this tab goes.
try {
    window.sessionStorage.removeItem('capell-assistant')
} catch (error) {
    // This browser keeps nothing for a tab.
}
