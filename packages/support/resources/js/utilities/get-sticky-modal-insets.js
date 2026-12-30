// The heights that the sticky header and footer of the surrounding modal cover at the top and bottom of its window.
export default function getStickyModalInsets(element) {
    const modalWindow = element.closest('.fi-modal-window')

    const getStickyHeight = (selector) => {
        const section = modalWindow?.querySelector(`:scope > ${selector}`)

        return section && getComputedStyle(section).position === 'sticky'
            ? section.offsetHeight
            : 0
    }

    return {
        top: getStickyHeight('.fi-modal-header'),
        bottom: getStickyHeight('.fi-modal-footer'),
    }
}
