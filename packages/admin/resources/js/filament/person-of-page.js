// Whom this page was drawn for. The server saves nothing from it in the name of somebody else, who may have
// signed in in another tab before this page could notice.
export function personOfPage(page = document) {
    const check = page.querySelector('[data-capell-signed-out]')?.dataset?.check

    return check
        ? new URL(check, 'https://page.invalid').searchParams.get('person')
        : null
}
