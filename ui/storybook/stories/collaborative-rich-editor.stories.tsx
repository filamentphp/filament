import {
    Notifications,
    type SchemaComponent,
    TranslationProvider,
    useTranslations,
} from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { useEffect, useMemo, useReducer, useState } from 'react'

import {
    component,
    form,
    methodButton,
    radio,
    SchemaStory,
    section,
    text,
    textEntry,
    textInput,
} from './support/schema'
import type { Server } from './support/server'
import { type Snapshot, sharedDescription } from './support/shared-description'

const english = {
    first: 'Maya',
    second: 'Omar',
    product: 'Linen tote',
    description: 'Lightweight, with a deep inside pocket.',
    external: 'Now available in two sizes.',
    loading: 'Loading…',
    edit: 'Edit product',
    hint: 'Both copies sync through Hocuspocus.',
    connection: ':name: :state',
    connecting: 'Connecting…',
    connected: 'Online',
    offline: 'Offline',
    unavailable: 'The sync server is unavailable',
    unavailableDescription: 'It runs only while Storybook runs in development.',
    goOffline: 'Take :name offline',
    reconnect: 'Reconnect :name',
    discuss: 'Discuss selected passage',
    select: 'Select a passage in :name’s copy first',
    noDiscussion: 'No discussion yet',
    noDiscussionDescription:
        'Select a passage in :name’s copy, then discuss it.',
    intact: 'Discussion attached to “:quote”',
    intactDescription: 'Edits elsewhere don’t move it.',
    edited: 'The passage “:quote” changed',
    editedDescription: 'Check that the discussion still applies.',
    removed: 'The passage “:quote” was removed',
    removedDescription: 'The discussion stays, detached from the text.',
    price: 'Price (USD)',
    saveProduct: 'Save product',
    priceSaved: 'Price saved',
    priceSavedDescription:
        'The description isn’t submitted, so the draft and the published description are unchanged.',
    draft: 'Saved draft',
    save: 'Save draft',
    saved: 'Saved version :number',
    empty: 'Save a draft to choose a version to publish.',
    versionLabel: 'Version to publish',
    version: 'Version :number',
    publish: 'Publish version',
    published: 'Published product',
    descriptionLabel: 'Description',
    priceValue: '$:price',
    simulate: 'Simulate a change outside this draft',
    revoke: 'Revoke publishing permission',
    grant: 'Restore publishing permission',
    change: 'Change published description',
    denied: 'You no longer have permission to publish',
    conflict: 'The published description changed',
    conflictDescription:
        'It no longer matches the one this version was based on. Your draft is intact. Compare them before publishing.',
    current: 'Version :number is already published',
    success: 'Published version :number',
    successDescription: 'Later edits stay in the draft.',
}

const arabic = {
    first: 'مايا',
    second: 'عمر',
    product: 'حقيبة من الكتان',
    description: 'خفيفة الوزن وبها جيب داخلي عميق.',
    external: 'متوفرة الآن بمقاسين.',
    loading: 'جارٍ التحميل…',
    edit: 'تعديل المنتج',
    hint: 'تتزامن النسختان عبر Hocuspocus.',
    connection: ':name: :state',
    connecting: 'جارٍ الاتصال…',
    connected: 'في وضع الاتصال',
    offline: 'في وضع عدم الاتصال',
    unavailable: 'خادم المزامنة غير متاح',
    unavailableDescription: 'لا يعمل إلا أثناء تشغيل Storybook في وضع التطوير.',
    goOffline: 'قطع اتصال :name',
    reconnect: 'إعادة اتصال :name',
    discuss: 'مناقشة المقطع المحدد',
    select: 'حدد مقطعًا في نسخة :name أولًا',
    noDiscussion: 'لا توجد مناقشة بعد',
    noDiscussionDescription: 'حدد مقطعًا في نسخة :name ثم ناقشه.',
    intact: 'المناقشة مرتبطة بـ «:quote»',
    intactDescription: 'لا تنقلها التعديلات في مواضع أخرى.',
    edited: 'تغيّر المقطع «:quote»',
    editedDescription: 'تحقق من أن المناقشة لا تزال تنطبق عليه.',
    removed: 'حُذف المقطع «:quote»',
    removedDescription: 'تبقى المناقشة منفصلة عن النص.',
    price: 'السعر بالدولار الأمريكي',
    saveProduct: 'حفظ المنتج',
    priceSaved: 'حُفظ السعر',
    priceSavedDescription:
        'لا يُرسل الوصف، لذا لم تتغير المسودة ولا الوصف المنشور.',
    draft: 'المسودة المحفوظة',
    save: 'حفظ المسودة',
    saved: 'حُفظ الإصدار :number',
    empty: 'احفظ مسودة لاختيار إصدار للنشر.',
    versionLabel: 'الإصدار المراد نشره',
    version: 'الإصدار :number',
    publish: 'نشر الإصدار',
    published: 'المنتج المنشور',
    descriptionLabel: 'الوصف',
    priceValue: ':price دولارًا',
    simulate: 'محاكاة تغيير خارج المسودة',
    revoke: 'سحب صلاحية النشر',
    grant: 'استعادة صلاحية النشر',
    change: 'تغيير الوصف المنشور',
    denied: 'لم تعد لديك صلاحية النشر',
    conflict: 'تغيّر الوصف المنشور',
    conflictDescription:
        'لم يعد يطابق الوصف الذي بُني عليه هذا الإصدار. مسودتك محفوظة. قارن بينهما قبل النشر.',
    current: 'الإصدار :number منشور بالفعل',
    success: 'نُشر الإصدار :number',
    successDescription: 'تبقى التعديلات اللاحقة في المسودة.',
    'filament-forms::components.rich_editor.toolbar.label': 'التنسيق',
    'filament-forms::components.rich_editor.tools.bold': 'عريض',
    'filament-forms::components.rich_editor.tools.italic': 'مائل',
    'filament-forms::components.rich_editor.tools.lead': 'نص بارز',
    'filament-forms::components.rich_editor.tools.bullet_list': 'قائمة نقطية',
    'filament-forms::components.rich_editor.tools.undo': 'تراجع',
    'filament-forms::components.rich_editor.tools.redo': 'إعادة',
    'filament-forms::form.submitting': 'جارٍ الإرسال…',
    'filament-notifications::notification.actions.close.label': 'إغلاق الإشعار',
    'filament-notifications::notification.pending_announcement': 'جارٍ التحميل',
    'filament-notifications::notification.region_label': 'التنبيهات',
} satisfies Record<keyof typeof english | `filament-${string}`, string>

// The story's server stands in for the host. The rendered prototype answers
// through it, so it can read and change the prototype's state.
const host: { server?: Server } = {}
const server: Server = (request) => host.server?.(request) ?? { result: null }

// Header actions sit in one row, as in a panel.
const headerActions = (schema: SchemaComponent[]) =>
    component(
        'slot',
        { slot: 'afterHeader' },
        { schema, schemaLayout: { alignment: 'end' } },
    )

function description(product: string, text: string): Snapshot {
    return {
        document: JSON.stringify({
            type: 'doc',
            content: [
                {
                    type: 'paragraph',
                    content: [
                        {
                            type: 'text',
                            marks: [{ type: 'bold' }],
                            text: product,
                        },
                    ],
                },
                { type: 'paragraph', content: [{ type: 'text', text }] },
            ],
        }),
        html: `<p><strong>${product}</strong></p><p>${text}</p>`,
        text: `${product} ${text}`,
    }
}

function editor(
    name: string,
    label: string,
    extensions: string[],
    loading: string,
) {
    return component(
        'rich-editor',
        {
            name,
            label,
            disabled: false,
            extensions,
            toolbarButtons: [
                ['bold', 'italic', 'lead', 'bulletList'],
                ['undo', 'redo'],
            ],
            helperText: null,
            required: false,
            live: null,
            placeholder: null,
            loadingPlaceholder: loading,
            linkProtocols: ['http', 'https'],
            minHeight: '6rem',
            maxHeight: null,
            stickyToolbar: false,
            textColors: {},
            floatingToolbars: [],
        },
        // A new session needs new editors, which read their extensions once.
        { key: `product.${extensions[0]}` },
    )
}

function Prototype({ room: name }: { room: string }) {
    const t = useTranslations()
    const initial = useMemo(
        () => description(t('product'), t('description')),
        [t],
    )
    const external = useMemo(
        () => description(t('product'), t('external')),
        [t],
    )
    const [room, setRoom] = useState<ReturnType<typeof sharedDescription>>()
    const [, changed] = useReducer((count: number) => count + 1, 0)
    const [versions, setVersions] = useState<(Snapshot & { base: string })[]>(
        [],
    )
    // The published description the shared draft builds on. Only this
    // draft's own publishing moves it, never a change made elsewhere.
    const [base, setBase] = useState(initial.document)
    const [published, setPublished] = useState(initial)
    const [allowed, setAllowed] = useState(true)
    const [price, setPrice] = useState('42')
    const state = useMemo(
        () => ({
            first: { document: initial.document },
            second: { document: initial.document },
            price: '42',
        }),
        [initial],
    )

    useEffect(() => {
        const session = sharedDescription(name, initial.document, changed)
        setRoom(session)
        return () => session.destroy()
    }, [name, initial])

    if (!room) return null

    const people = [t('first'), t('second')]
    const connections = room.connections()
    const passage = room.passage()
    const unavailable = connections.includes('unavailable')

    const productFields = [
        ...(['first', 'second'] as const).map((field, index) =>
            editor(field, people[index], room.extensions[index], t('loading')),
        ),
        textInput('price', t('price'), {
            required: true,
            inputMode: 'decimal',
        }),
    ]
    const versionFields = [
        radio('version', t('versionLabel'), {
            cards: true,
            options: versions.map((_, index) => ({
                value: String(index + 1),
                label: t('version', { number: index + 1 }),
            })),
            descriptions: Object.fromEntries(
                versions.map((version, index) => [
                    String(index + 1),
                    version.text,
                ]),
            ),
        }),
    ]

    host.server = (request) => {
        const done = (
            title: string,
            status: 'success' | 'info' | 'warning' | 'danger',
            body?: string,
        ) => ({ result: null, notifications: [{ title, status, body }] })
        // A form reloads its values after every submission.
        const reload = (schema: SchemaComponent[]) => ({
            submitted: { state: request.state, schema },
        })

        switch (request.component) {
            case 'actions.connection':
                room.setOnline(1, connections[1] === 'offline')
                return { result: null }
            case 'actions.discuss':
                return room.anchor()
                    ? { result: null }
                    : done(t('select', { name: people[0] }), 'warning')
            case 'actions.save': {
                const number = versions.length + 1
                setVersions([...versions, { ...room.snapshot(), base }])
                return done(t('saved', { number }), 'success')
            }
            case 'actions.permission':
                setAllowed(!allowed)
                return { result: null }
            case 'actions.change':
                setPublished(external)
                return { result: null }
            // Like a field that isn't submitted, the description stays out
            // of the product's save: only the price is stored.
            case 'product':
                if (request.method !== 'submit') break
                setPrice(String(request.state.price as string))
                return {
                    ...done(
                        t('priceSaved'),
                        'success',
                        t('priceSavedDescription'),
                    ),
                    ...reload(productFields),
                }
            case `versions.${versions.length}`: {
                if (request.method !== 'submit') break
                const number = Number(request.state.version)
                const version = versions[number - 1]
                const outcome = () => {
                    if (!allowed) return done(t('denied'), 'danger')
                    if (published.document === version.document)
                        return done(t('current', { number }), 'info')
                    if (published.document !== version.base)
                        return done(
                            t('conflict'),
                            'warning',
                            t('conflictDescription'),
                        )
                    setPublished(version)
                    setBase(version.document)
                    return done(
                        t('success', { number }),
                        'success',
                        t('successDescription'),
                    )
                }
                return { ...outcome(), ...reload(versionFields) }
            }
        }
        return { result: null }
    }

    const discussion: SchemaComponent = component('callout', {
        extraAttributes: { role: 'status' },
        ...(passage
            ? {
                  heading: t(passage.state, { quote: passage.quote }),
                  description: t(`${passage.state}Description`),
                  status: {
                      intact: 'info',
                      edited: 'warning',
                      removed: 'danger',
                  }[passage.state],
              }
            : {
                  heading: t('noDiscussion'),
                  description: t('noDiscussionDescription', {
                      name: people[0],
                  }),
                  color: null,
              }),
    })

    return (
        <Notifications>
            <SchemaStory
                wide
                schema={[
                    section({ heading: t('edit'), description: t('hint') }, [
                        headerActions([
                            methodButton(
                                t(
                                    connections[1] === 'offline'
                                        ? 'reconnect'
                                        : 'goOffline',
                                    { name: people[1] },
                                ),
                                'connection',
                                {
                                    color: 'gray',
                                    disabled: [
                                        'connecting',
                                        'unavailable',
                                    ].includes(connections[1]),
                                },
                            ),
                            methodButton(t('discuss'), 'discuss', {
                                color: 'gray',
                            }),
                        ]),
                        ...(unavailable
                            ? [
                                  component('callout', {
                                      heading: t('unavailable'),
                                      description: t('unavailableDescription'),
                                      status: 'warning',
                                  }),
                              ]
                            : []),
                        ...(unavailable
                            ? []
                            : [
                                  text(
                                      connections
                                          .map((connection, index) =>
                                              t('connection', {
                                                  name: people[index],
                                                  state: t(connection),
                                              }),
                                          )
                                          .join(' · '),
                                  ),
                              ]),
                        discussion,
                        form(productFields, state, {
                            key: 'product',
                            submitActionLabel: t('saveProduct'),
                            schemaLayout: { columns: { default: 1, md: 2 } },
                            successNotification: null,
                        }),
                    ]),
                    section({ heading: t('draft') }, [
                        headerActions([
                            methodButton(t('save'), 'save', {
                                disabled: connections[0] !== 'connected',
                            }),
                        ]),
                        versions.length
                            ? form(
                                  versionFields,
                                  { version: String(versions.length) },
                                  {
                                      // Selects the newest version after each save.
                                      key: `versions.${versions.length}`,
                                      submitActionLabel: t('publish'),
                                      successNotification: null,
                                  },
                              )
                            : text(t('empty')),
                    ]),
                    section({ heading: t('published') }, [
                        textEntry(t('descriptionLabel'), published.html, {
                            html: true,
                            richContent: true,
                        }),
                        textEntry(t('price'), t('priceValue', { price })),
                    ]),
                    section({ heading: t('simulate') }, [
                        headerActions([
                            methodButton(
                                t(allowed ? 'revoke' : 'grant'),
                                'permission',
                                { color: 'gray' },
                            ),
                            methodButton(t('change'), 'change', {
                                color: 'gray',
                                disabled:
                                    published.document === external.document,
                            }),
                        ]),
                    ]),
                ]}
            />
        </Notifications>
    )
}

export default {
    title: 'Compositions/Collaborative rich editor',
    parameters: { server },
} satisfies Meta

/**
 * Two editors share a draft through Storybook's Hocuspocus server. Take Omar
 * offline, edit both copies, then reconnect him. Open the story in another tab
 * to join as more participants.
 */
export const SharedDraft: StoryObj = {
    render: () => (
        <TranslationProvider locale="en" translations={english}>
            <Prototype room="description.en" />
        </TranslationProvider>
    ),
}

/** The same prototype in Arabic, right to left. */
export const Arabic: StoryObj = {
    globals: { direction: 'rtl' },
    render: () => (
        <TranslationProvider locale="ar" direction="rtl" translations={arabic}>
            <Prototype room="description.ar" />
        </TranslationProvider>
    ),
}
