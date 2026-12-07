// Keeps a link's tracked event name (data-capell-insights-event) in the rich editor.
// Uses Filament's TipTap instance so the attribute joins its link mark's schema.
const ATTRIBUTE = 'data-capell-insights-event'
const NAME = /^[a-z0-9_]{1,64}$/

export const validName = (name) =>
    typeof name === 'string' && NAME.test(name) ? name : null

export default function () {
    return window.FilamentRichEditor.tiptap.core.Extension.create({
        name: 'capellInsightsTrackedEvent',
        addGlobalAttributes() {
            return [
                {
                    types: ['link'],
                    attributes: {
                        insightsEvent: {
                            default: null,
                            parseHTML: (element) =>
                                validName(element.getAttribute(ATTRIBUTE)),
                            renderHTML: (attributes) => {
                                const name = validName(attributes.insightsEvent)

                                return name === null
                                    ? {}
                                    : { [ATTRIBUTE]: name }
                            },
                        },
                    },
                },
            ]
        },
    })
}
