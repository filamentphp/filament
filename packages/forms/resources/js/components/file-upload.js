import * as FilePond from 'filepond'
import Cropper from 'cropperjs'
import mime from 'mime'
import FilePondPluginFileValidateSize from 'filepond-plugin-file-validate-size'
import FilePondPluginFileValidateType from 'filepond-plugin-file-validate-type'
import FilePondPluginImageCrop from 'filepond-plugin-image-crop'
import FilePondPluginImageEdit from 'filepond-plugin-image-edit'
import FilePondPluginImageExifOrientation from 'filepond-plugin-image-exif-orientation'
import FilePondPluginImagePreview from 'filepond-plugin-image-preview'
import FilePondPluginImageResize from 'filepond-plugin-image-resize'
import FilePondPluginImageTransform from 'filepond-plugin-image-transform'
import FilePondPluginMediaPreview from './file-upload/filepond-plugin-media-preview.js'
import {
    observeFieldAccessibility,
    setFieldAccessibilityAttributes,
} from '../utilities/field-accessibility.js'

FilePond.registerPlugin(FilePondPluginFileValidateSize)
FilePond.registerPlugin(FilePondPluginFileValidateType)
FilePond.registerPlugin(FilePondPluginImageCrop)
FilePond.registerPlugin(FilePondPluginImageEdit)
FilePond.registerPlugin(FilePondPluginImageExifOrientation)
FilePond.registerPlugin(FilePondPluginImagePreview)
FilePond.registerPlugin(FilePondPluginImageResize)
FilePond.registerPlugin(FilePondPluginImageTransform)
FilePond.registerPlugin(FilePondPluginMediaPreview)

// FilePond adds a dropped link, or the first `src` in dropped or pasted HTML, as
// a URL to download and upload. Only accept files from drops, pastes and the
// file browser. Files added through the FilePond API do not use this filter.
FilePond.registerPlugin(({ addFilter }) => {
    addFilter('ADD_ITEMS', (items) =>
        Promise.resolve(items.filter((item) => typeof item !== 'string')),
    )

    return { options: {} }
})

window.FilePond = FilePond

// FilePond gives a pasted file to every instance on the page that allows
// pasting. Fields take pastes from one shared listener instead, and give them
// to the upload that is focused or under the pointer, or to the only one shown.
const pasteTargets = new Set()

const isEditableElement = (element) =>
    element instanceof HTMLElement &&
    (element.isContentEditable ||
        ['INPUT', 'SELECT', 'TEXTAREA'].includes(element.tagName))

const isHiddenElement = (element) =>
    element.offsetParent === null ||
    getComputedStyle(element).visibility === 'hidden'

const handlePaste = (event) => {
    const files = Array.from(event.clipboardData?.files ?? [])

    if (!files.length) {
        return
    }

    const visibleTargets = [...pasteTargets].filter(
        ({ element }) => !isHiddenElement(element),
    )
    const focusedTarget = visibleTargets.find(({ element }) =>
        element.contains(document.activeElement),
    )

    if (!focusedTarget && isEditableElement(document.activeElement)) {
        return
    }

    const pasteTarget =
        focusedTarget ??
        (visibleTargets.length === 1
            ? visibleTargets[0]
            : visibleTargets.find(({ element }) => element.matches(':hover')))

    pasteTarget?.addFiles(files)
}

const addPasteTarget = (pasteTarget) => {
    if (!pasteTargets.size) {
        document.addEventListener('paste', handlePaste)
    }

    pasteTargets.add(pasteTarget)
}

const removePasteTarget = (pasteTarget) => {
    pasteTargets.delete(pasteTarget)

    if (!pasteTargets.size) {
        document.removeEventListener('paste', handlePaste)
    }
}

export default function fileUploadFormComponent({
    acceptedFileTypes,
    automaticallyCropImagesAspectRatio,
    automaticallyOpenImageEditorForAspectRatio,
    automaticallyResizeImagesHeight,
    automaticallyResizeImagesMode,
    automaticallyResizeImagesWidth,
    canEditSvgs,
    confirmSvgEditingMessage,
    disabledSvgEditingMessage,
    downloadActionLabel,
    hasCircleCropper,
    hasImageEditor,
    imageEditorEmptyFillColor,
    imageEditorMode,
    imageEditorViewportHeight,
    imageEditorViewportWidth,
    imagePreviewHeight,
    isAvatar,
    isDeletable,
    isDisabled,
    isDownloadable,
    isImageEditorExplicitlyEnabled,
    isMultiple,
    isOpenable,
    isPasteable,
    isPreviewable,
    isReorderable,
    isSvgEditingConfirmed,
    itemPanelAspectRatio,
    loadingIndicatorPosition,
    locale,
    maxFiles,
    maxFilesValidationMessage,
    maxParallelUploads,
    maxSize,
    mimeTypeMap,
    minSize,
    openActionLabel,
    panelAspectRatio,
    panelLayout,
    placeholder,
    removeUploadedFileButtonPosition,
    shouldAppendFiles,
    shouldAutomaticallyUpscaleImagesWhenResizing,
    shouldOrientImageFromExif,
    shouldTransformImage,
    state,
    statePath,
    uploadButtonPosition,
    uploadingMessage,
    uploadProgressIndicatorPosition,
}) {
    let isDestroyed = false
    let pasteTarget = null

    return {
        fileKeyIndex: {},

        form: null,

        pond: null,

        shouldUpdateState: true,

        activeUploads: 0,

        state,

        lastState: null,

        error: null,

        uploadedFileIndex: {},

        isEditorOpen: false,

        isEditorOpenedForAspectRatio: false,

        isEditorTrapActive: false,

        isProcessingFiles: false,

        editingFile: {},

        editingFileId: null,

        currentRatio: '',

        editor: {},

        visibilityObserver: null,

        intersectionObserver: null,
        accessibilityObserver: null,

        isInitializing: false,

        async init() {
            if (isDestroyed || this.pond || this.isInitializing) {
                return
            }

            this.isInitializing = true
            this.form = this.$el.closest('form')

            // https://github.com/filamentphp/filament/issues/15394
            // https://github.com/filamentphp/filament/issues/16253
            // https://github.com/filamentphp/filament/issues/19522
            if (!this.visibilityObserver) {
                const onVisible = () => {
                    if (isHiddenElement(this.$el)) {
                        return
                    }

                    if (!this.pond) {
                        this.init()
                    } else {
                        requestAnimationFrame(() =>
                            document.dispatchEvent(
                                new Event('visibilitychange'),
                            ),
                        )
                    }
                }

                this.visibilityObserver = new ResizeObserver(() => onVisible())
                this.visibilityObserver.observe(this.$el)

                this.intersectionObserver = new IntersectionObserver(
                    (entries) => {
                        if (entries[0]?.isIntersecting) {
                            onVisible()
                        }
                    },
                    { threshold: 0 },
                )
                this.intersectionObserver.observe(this.$el)
            }

            if (isHiddenElement(this.$el)) {
                this.isInitializing = false

                return
            }

            const files = await this.getFiles()

            if (isDestroyed) {
                this.isInitializing = false

                return
            }

            const input = this.$refs.input
            const inputLabelledBy = input.getAttribute('aria-labelledby')

            this.pond = FilePond.create(input, {
                ...(locales[locale] ?? locales['en']),
                acceptedFileTypes,
                allowImageExifOrientation: shouldOrientImageFromExif,
                allowPaste: false,
                allowRemove: isDeletable && !isDisabled,
                allowReorder: isReorderable && !isDisabled,
                allowImagePreview: isPreviewable,
                allowVideoPreview: isPreviewable,
                allowAudioPreview: isPreviewable,
                allowImageTransform: shouldTransformImage,
                beforeAddFile: async (fileItem) => {
                    if (!automaticallyOpenImageEditorForAspectRatio) {
                        return true
                    }

                    if (!(fileItem.file instanceof File)) {
                        return true
                    }

                    if (!fileItem.file.type.startsWith('image/')) {
                        return true
                    }

                    if (await this.checkImageAspectRatio(fileItem.file)) {
                        return true
                    }

                    this.isEditorOpenedForAspectRatio = true

                    this.loadEditor(fileItem.file)

                    return false
                },
                credits: false,
                files,
                imageCropAspectRatio: automaticallyCropImagesAspectRatio,
                imagePreviewHeight,
                imageResizeTargetHeight: automaticallyResizeImagesHeight,
                imageResizeTargetWidth: automaticallyResizeImagesWidth,
                imageResizeMode: automaticallyResizeImagesMode,
                imageResizeUpscale:
                    shouldAutomaticallyUpscaleImagesWhenResizing,
                imageTransformOutputStripImageHead: false,
                itemInsertLocation: shouldAppendFiles ? 'after' : 'before',
                ...(placeholder !== null && { labelIdle: placeholder }),
                // FilePond marks its file input as invalid while the field shows a
                // file that failed to load, such as a refused one, even with
                // `checkValidity` disabled. That silently blocks form submission.
                labelInvalidField: '',
                maxFiles,
                maxFileSize: maxSize,
                mediaPreviewHeight: imagePreviewHeight,
                minFileSize: minSize,
                ...(maxParallelUploads && { maxParallelUploads }),
                oninit: () => {
                    if (isDestroyed) {
                        return
                    }

                    const browser =
                        this.pond.element.querySelector('.filepond--browser')

                    if (inputLabelledBy) {
                        browser?.setAttribute(
                            'aria-labelledby',
                            inputLabelledBy,
                        )
                    }

                    const description =
                        browser?.getAttribute('aria-describedby')
                    const sync = (attributes, source) => {
                        const browseDescription = attributes['aria-describedby']

                        if (
                            source.hasAttribute(
                                'data-preserve-filepond-description',
                            )
                        ) {
                            attributes['aria-describedby'] =
                                [description, attributes['aria-describedby']]
                                    .filter(Boolean)
                                    .join(' ') || null
                        }

                        setFieldAccessibilityAttributes(browser, attributes)
                        setFieldAccessibilityAttributes(
                            this.pond.element.querySelector(
                                '.filepond--label-action',
                            ),
                            { 'aria-describedby': browseDescription },
                        )
                    }

                    this.accessibilityObserver = observeFieldAccessibility(
                        this.$el,
                        sync,
                    )
                },
                styleButtonProcessItemPosition: uploadButtonPosition,
                styleButtonRemoveItemPosition: removeUploadedFileButtonPosition,
                styleItemPanelAspectRatio: itemPanelAspectRatio,
                styleLoadIndicatorPosition: loadingIndicatorPosition,
                stylePanelAspectRatio: panelAspectRatio,
                stylePanelLayout: panelLayout,
                styleProgressIndicatorPosition: uploadProgressIndicatorPosition,
                server: {
                    load: async (source, load) => {
                        const uploadedFile =
                            this.fileKeyIndex[this.uploadedFileIndex[source]]
                        let response = await fetch(source, {
                            cache: 'no-store',
                        })
                        let blob = await response.blob()

                        blob.name = uploadedFile?.name

                        load(blob)
                    },
                    process: (
                        fieldName,
                        file,
                        metadata,
                        load,
                        error,
                        progress,
                        abort,
                    ) => {
                        this.activeUploads++
                        this.shouldUpdateState = false

                        const cancelUpload = this.$wire.cancelUpload

                        let fileKey = (
                            [1e7] +
                            -1e3 +
                            -4e3 +
                            -8e3 +
                            -1e11
                        ).replace(/[018]/g, (c) =>
                            (
                                c ^
                                (crypto.getRandomValues(new Uint8Array(1))[0] &
                                    (15 >> (c / 4)))
                            ).toString(16),
                        )

                        const finishUpload = () => {
                            this.activeUploads--

                            if (this.activeUploads <= 0) {
                                this.shouldUpdateState = true
                            }
                        }

                        this.$wire.upload(
                            `${statePath}.${fileKey}`,
                            file,
                            () => {
                                finishUpload()

                                load(fileKey)
                            },
                            (...args) => {
                                finishUpload()

                                error(...args)
                            },
                            (progressEvent) =>
                                progress(
                                    true,
                                    progressEvent.detail.progress,
                                    100,
                                ),
                        )

                        return {
                            abort: () => {
                                finishUpload()

                                cancelUpload(`${statePath}.${fileKey}`)

                                abort()
                            },
                        }
                    },
                    remove: async (source, load) => {
                        let fileKey = this.uploadedFileIndex[source] ?? null

                        if (!fileKey) {
                            return
                        }

                        await this.$deleteUploadedFile({ fileKey })

                        load()
                    },
                    revert: async (uniqueFileId, load) => {
                        await this.$removeUploadedFile({
                            fileKey: uniqueFileId,
                        })

                        load()
                    },
                },
                allowImageEdit: isImageEditorExplicitlyEnabled && !isDisabled,
                imageEditEditor: {
                    open: (file) => this.loadEditor(file),
                    onconfirm: () => {},
                    oncancel: () => this.closeEditor(),
                    onclose: () => this.closeEditor(),
                },
                fileValidateTypeDetectType: (source, detectedType) => {
                    return new Promise((resolve, reject) => {
                        const extension = source.name
                            .split('.')
                            .pop()
                            .toLowerCase()
                        const mimeType =
                            mimeTypeMap[extension] ||
                            detectedType ||
                            mime.getType(extension)

                        mimeType ? resolve(mimeType) : reject()
                    })
                },
            })

            if (isPasteable && !isDisabled) {
                pasteTarget = {
                    element: this.$el,
                    addFiles: (files) => {
                        // The image editor keeps focus inside the field while
                        // it is open, so a paste there must not replace the
                        // file being edited.
                        if (this.isEditorOpen) {
                            return
                        }

                        // Like a drop, a paste that does not fit is refused
                        // as a whole.
                        const fileCount =
                            this.pond.getFiles().length + files.length

                        if (
                            isMultiple
                                ? maxFiles && fileCount > maxFiles
                                : files.length > 1
                        ) {
                            this.error = maxFilesValidationMessage

                            return
                        }

                        this.pond
                            .addFiles(files)
                            // FilePond already shows the files it refuses, such
                            // as those of an invalid type, in the field.
                            .catch(() => {})
                    },
                }

                addPasteTarget(pasteTarget)
            }

            this.lastState = JSON.stringify(this.state)

            this.$watch('state', async () => {
                if (!this.pond) {
                    return
                }

                if (this.state === undefined) {
                    return
                }

                // We don't want to overwrite the files that are already in the input, if they haven't been saved yet.
                if (
                    this.state !== null &&
                    Object.values(this.state).filter((file) =>
                        file.startsWith('livewire-file:'),
                    ).length
                ) {
                    this.lastState = null

                    return
                }

                // A file that FilePond refused or could not upload never gets a server ID.
                const hasFailed = (file) =>
                    file.origin === FilePond.FileOrigin.INPUT &&
                    [
                        FilePond.FileStatus.LOAD_ERROR,
                        FilePond.FileStatus.PROCESSING_ERROR,
                    ].includes(file.status)

                // Replacing a stored file updates the state before its replacement
                // starts uploading. Keep files that do not have a server ID yet.
                const shouldUpdateFiles = () =>
                    this.shouldUpdateState &&
                    !this.pond
                        .getFiles()
                        .some(
                            (file) =>
                                file.origin === FilePond.FileOrigin.INPUT &&
                                !file.serverId &&
                                !hasFailed(file),
                        )

                // Keep failed files in the field, so their error messages stay visible,
                // without taking up slots that stored files need. In a single-file
                // field, FilePond replaces a failed file with the stored one.
                const updateFiles = (files) => {
                    const remainingSlots =
                        isMultiple && maxFiles !== null
                            ? Math.max(0, maxFiles - files.length)
                            : undefined

                    this.pond.files = [
                        ...files,
                        ...this.pond
                            .getFiles()
                            .filter(hasFailed)
                            .slice(0, remainingSlots)
                            .map(({ source }) => ({ source })),
                    ]
                }

                if (!shouldUpdateFiles()) {
                    this.lastState = null

                    return
                }

                const newState = JSON.stringify(this.state)

                // Don't do anything if the state hasn't changed
                if (newState === this.lastState) {
                    return
                }

                const previousState = JSON.parse(this.lastState ?? '{}') ?? {}

                this.lastState = newState

                // Skip refetching on a pure reorder: re-requesting file URLs here would
                // regenerate a fresh signed URL per file on private disks, breaking browser caching.
                const previousFileKeys = Object.keys(previousState)
                const newFileKeys = Object.keys(this.state ?? {})

                const isPureReorder =
                    newFileKeys.length === previousFileKeys.length &&
                    newFileKeys.length ===
                        Object.keys(this.fileKeyIndex).length &&
                    newFileKeys.every(
                        (fileKey) =>
                            previousState[fileKey] === this.state[fileKey] &&
                            this.fileKeyIndex[fileKey],
                    )

                if (isPureReorder) {
                    this.fileKeyIndex = Object.fromEntries(
                        newFileKeys.map((fileKey) => [
                            fileKey,
                            this.fileKeyIndex[fileKey],
                        ]),
                    )

                    updateFiles(this.buildPondFiles())

                    return
                }

                const files = await this.getFiles()

                if (
                    isDestroyed ||
                    !this.pond ||
                    newState !== JSON.stringify(this.state)
                ) {
                    return
                }

                if (!shouldUpdateFiles()) {
                    this.lastState = null

                    return
                }

                updateFiles(files)
            })

            this.pond.on('reorderfiles', async (files) => {
                const orderedFileKeys = files
                    .map((file) =>
                        file.source instanceof File
                            ? file.serverId
                            : (this.uploadedFileIndex[file.source] ?? null),
                    ) // file.serverId is null for a file that is not yet uploaded
                    .filter((fileKey) => fileKey)

                const fileKeys = shouldAppendFiles
                    ? orderedFileKeys
                    : orderedFileKeys.reverse()

                await this.$reorderUploadedFiles({ fileKeys })
            })

            this.pond.on('addfile', async (error, fileItem) => {
                if (isDestroyed || error) {
                    return
                }

                if (!isDownloadable) {
                    return
                }

                if (isAvatar) {
                    return
                }

                this.insertDownloadLink(fileItem)
            })

            this.pond.on('addfile', async (error, fileItem) => {
                if (isDestroyed || error) {
                    return
                }

                if (!isOpenable) {
                    return
                }

                if (isAvatar) {
                    return
                }

                this.insertOpenLink(fileItem)
            })

            this.pond.on('addfilestart', async (file) => {
                if (isDestroyed) {
                    return
                }

                this.error = null

                handleFileProcessingStart(file)
            })

            const handleFileProcessingStart = (file) => {
                if (isDestroyed) {
                    return
                }

                if (
                    file.status !== FilePond.FileStatus.PROCESSING_QUEUED &&
                    file.status !== FilePond.FileStatus.PROCESSING
                ) {
                    return
                }

                if (this.isProcessingFiles) {
                    return
                }

                this.isProcessingFiles = true

                this.dispatchFormEvent('form-processing-started', {
                    message: uploadingMessage,
                })
            }

            this.pond.on('processfilestart', handleFileProcessingStart)

            const handleFileProcessing = async () => {
                if (isDestroyed || !this.pond) {
                    return
                }

                if (
                    this.pond
                        .getFiles()
                        .filter(
                            (file) =>
                                file.status ===
                                    FilePond.FileStatus.PROCESSING ||
                                file.status ===
                                    FilePond.FileStatus.PROCESSING_QUEUED,
                        ).length
                ) {
                    return
                }

                if (!this.isProcessingFiles) {
                    return
                }

                this.isProcessingFiles = false

                this.dispatchFormEvent('form-processing-finished')
            }

            this.pond.on('processfile', handleFileProcessing)

            this.pond.on('processfileabort', handleFileProcessing)

            this.pond.on('processfilerevert', handleFileProcessing)

            this.pond.on('removefile', handleFileProcessing)

            this.pond.on('warning', (warning) => {
                if (warning.body === 'Max files') {
                    this.error = maxFilesValidationMessage
                }
            })

            if (panelLayout === 'compact circle') {
                // The compact circle layout does not have enough space to render an error message inside the input.
                // As such, we need to display the error message outside of the input, using the `error` Alpine.js
                // property that is output as a message in the field's view.

                this.pond.on('error', (error) => {
                    // FilePond has a weird English translation for the error message when a file of an unexpected
                    // type is uploaded, for example: `File of invalid type: Expects  or image/*`. This is a
                    // hacky workaround to fix the message to be `File of invalid type: Expects image/*`.
                    this.error = `${error.main}: ${error.sub}`.replace(
                        'Expects  or',
                        'Expects',
                    )
                })
            }

            this.pond.on('removefile', () => (this.error = null))

            this.isInitializing = false

            this.$dispatch('async-component-ready')
        },

        dispatchFormEvent(name, detail = {}) {
            this.form?.dispatchEvent(
                new CustomEvent(name, {
                    composed: true,
                    cancelable: true,
                    detail,
                }),
            )
        },

        async getUploadedFiles() {
            const uploadedFiles = await this.$callSchemaComponentMethod(
                'getUploadedFiles',
                {},
                { async: true },
            )

            this.fileKeyIndex = uploadedFiles ?? {}

            this.uploadedFileIndex = Object.entries(this.fileKeyIndex)
                .filter(([key, value]) => value?.url)
                .reduce((obj, [key, value]) => {
                    obj[value.url] = key

                    return obj
                }, {})
        },

        async getFiles() {
            await this.getUploadedFiles()

            return this.buildPondFiles()
        },

        buildPondFiles() {
            let files = []

            for (const uploadedFile of Object.values(this.fileKeyIndex)) {
                if (!uploadedFile) {
                    continue
                }

                files.push({
                    source: uploadedFile.url,
                    options: {
                        metadata: {
                            openableUrl: uploadedFile.openableUrl,
                            downloadableUrl: uploadedFile.downloadableUrl,
                        },
                        type: 'local',
                        ...(!uploadedFile.type ||
                        (isPreviewable &&
                            (/^audio/.test(uploadedFile.type) ||
                                /^image/.test(uploadedFile.type) ||
                                /^video/.test(uploadedFile.type)))
                            ? {}
                            : {
                                  file: {
                                      name: uploadedFile.name,
                                      size: uploadedFile.size,
                                      type: uploadedFile.type,
                                  },
                              }),
                    },
                })
            }

            return shouldAppendFiles ? files : files.reverse()
        },

        insertDownloadLink(file) {
            if (file.origin !== FilePond.FileOrigin.LOCAL) {
                return
            }

            const anchor = this.getDownloadLink(file)

            if (!anchor) {
                return
            }

            document
                .getElementById(`filepond--item-${file.id}`)
                .querySelector('.filepond--file-info-main')
                .prepend(anchor)
        },

        insertOpenLink(file) {
            if (file.origin !== FilePond.FileOrigin.LOCAL) {
                return
            }

            const anchor = this.getOpenLink(file)

            if (!anchor) {
                return
            }

            document
                .getElementById(`filepond--item-${file.id}`)
                .querySelector('.filepond--file-info-main')
                .prepend(anchor)
        },

        getDownloadLink(file) {
            let downloadableUrl =
                file.getMetadata('downloadableUrl') ?? file.source

            if (!downloadableUrl) {
                return
            }

            const anchor = document.createElement('a')
            anchor.className = 'filepond--download-icon'
            anchor.href = downloadableUrl
            anchor.download = file.file.name

            // A published pre-change view override passes no label, so skip the attributes
            // instead of rendering a literal "undefined".
            if (downloadActionLabel) {
                anchor.setAttribute('aria-label', downloadActionLabel)
                anchor.setAttribute('title', downloadActionLabel)
            }

            return anchor
        },

        getOpenLink(file) {
            let openableUrl = file.getMetadata('openableUrl') ?? file.source

            if (!openableUrl) {
                return
            }

            const anchor = document.createElement('a')
            anchor.className = 'filepond--open-icon'
            anchor.href = openableUrl
            anchor.target = '_blank'

            // A published pre-change view override passes no label, so skip the attributes
            // instead of rendering a literal "undefined".
            if (openActionLabel) {
                anchor.setAttribute('aria-label', openActionLabel)
                anchor.setAttribute('title', openActionLabel)
            }

            return anchor
        },

        initEditor() {
            if (isDisabled) {
                return
            }

            if (!hasImageEditor) {
                return
            }

            const cropperOptions = {
                aspectRatio:
                    automaticallyOpenImageEditorForAspectRatio ??
                    imageEditorViewportWidth / imageEditorViewportHeight,
                autoCropArea: 1,
                center: true,
                cropBoxResizable: true,
                guides: true,
                highlight: true,
                responsive: true,
                toggleDragModeOnDblclick: true,
                viewMode: imageEditorMode,
                wheelZoomRatio: 0.02,
            }

            if (isImageEditorExplicitlyEnabled) {
                cropperOptions.crop = (event) => {
                    this.$refs.xPositionInput.value = Math.round(event.detail.x)
                    this.$refs.yPositionInput.value = Math.round(event.detail.y)
                    this.$refs.heightInput.value = Math.round(
                        event.detail.height,
                    )
                    this.$refs.widthInput.value = Math.round(event.detail.width)
                    this.$refs.rotationInput.value = event.detail.rotate
                }
            }

            this.editor = new Cropper(this.$refs.editor, cropperOptions)
        },

        closeEditor() {
            if (this.isEditorOpenedForAspectRatio) {
                if (this.editingFileId) {
                    this.pond.removeFile(this.editingFileId, { revert: true })
                }

                this.isEditorOpenedForAspectRatio = false
            }

            this.editingFile = {}
            this.editingFileId = null

            this.isEditorOpen = false
            this.isEditorTrapActive = false

            this.destroyEditor()
        },

        fixImageDimensions(file, callback) {
            if (file.type !== 'image/svg+xml') {
                return callback(file)
            }

            const svgReader = new FileReader()

            svgReader.onload = (event) => {
                const svgElement = new DOMParser()
                    .parseFromString(event.target.result, 'image/svg+xml')
                    ?.querySelector('svg')

                if (!svgElement) {
                    return callback(file)
                }

                const viewBoxAttribute = ['viewBox', 'ViewBox', 'viewbox'].find(
                    (attribute) => svgElement.hasAttribute(attribute),
                )

                if (!viewBoxAttribute) {
                    return callback(file)
                }

                const viewBox = svgElement
                    .getAttribute(viewBoxAttribute)
                    .split(' ')

                if (!viewBox || viewBox.length !== 4) {
                    return callback(file)
                }

                svgElement.setAttribute('width', parseFloat(viewBox[2]) + 'pt')
                svgElement.setAttribute('height', parseFloat(viewBox[3]) + 'pt')

                return callback(
                    new File(
                        [
                            new Blob(
                                [
                                    new XMLSerializer().serializeToString(
                                        svgElement,
                                    ),
                                ],
                                { type: 'image/svg+xml' },
                            ),
                        ],
                        file.name,
                        {
                            type: 'image/svg+xml',
                            _relativePath: '',
                        },
                    ),
                )
            }

            svgReader.readAsText(file)
        },

        loadEditor(file) {
            if (isDisabled) {
                return
            }

            if (!hasImageEditor) {
                return
            }

            if (!file) {
                return
            }

            const isFileSvg = file.type === 'image/svg+xml'

            if (!canEditSvgs && isFileSvg) {
                alert(disabledSvgEditingMessage)

                return
            }

            if (
                isSvgEditingConfirmed &&
                isFileSvg &&
                !confirm(confirmSvgEditingMessage)
            ) {
                return
            }

            this.editingFileId = this.pond
                .getFiles()
                .find((uploadedFile) => uploadedFile.file === file)?.id

            this.fixImageDimensions(file, (editingFile) => {
                if (isDestroyed) {
                    return
                }

                this.editingFile = editingFile

                this.initEditor()

                const editor = this.editor
                const reader = new FileReader()

                reader.onload = (event) => {
                    if (isDestroyed || this.editor !== editor) {
                        return
                    }

                    this.isEditorOpen = true

                    // Wait for Alpine's `x-show` to reveal the editor before trapping focus.
                    requestAnimationFrame(() =>
                        requestAnimationFrame(() => {
                            if (
                                isDestroyed ||
                                this.editor !== editor ||
                                !this.isEditorOpen ||
                                !this.$el.isConnected
                            ) {
                                return
                            }

                            this.isEditorTrapActive = true
                        }),
                    )

                    setTimeout(() => {
                        if (isDestroyed || this.editor !== editor) {
                            return
                        }

                        editor.replace(event.target.result)
                    }, 200)
                }

                reader.readAsDataURL(file)
            })
        },

        getRoundedCanvas(sourceCanvas) {
            let width = sourceCanvas.width
            let height = sourceCanvas.height

            let canvas = document.createElement('canvas')
            canvas.width = width
            canvas.height = height

            let context = canvas.getContext('2d')
            context.imageSmoothingEnabled = true
            context.drawImage(sourceCanvas, 0, 0, width, height)
            context.globalCompositeOperation = 'destination-in'
            context.beginPath()
            context.ellipse(
                width / 2,
                height / 2,
                width / 2,
                height / 2,
                0,
                0,
                2 * Math.PI,
            )
            context.fill()

            return canvas
        },

        saveEditor() {
            if (isDisabled) {
                return
            }

            if (!hasImageEditor) {
                return
            }

            this.isEditorOpenedForAspectRatio = false

            let croppedCanvas = this.editor.getCroppedCanvas({
                fillColor: imageEditorEmptyFillColor ?? 'transparent',
                height: automaticallyResizeImagesHeight,
                imageSmoothingEnabled: true,
                imageSmoothingQuality: 'high',
                width: automaticallyResizeImagesWidth,
            })

            if (hasCircleCropper) {
                croppedCanvas = this.getRoundedCanvas(croppedCanvas)
            }

            croppedCanvas.toBlob(
                (croppedImage) => {
                    if (isDestroyed || !this.pond) {
                        return
                    }

                    if (this.editingFileId) {
                        this.pond.removeFile(this.editingFileId, {
                            revert: true,
                        })
                    }

                    this.$nextTick(() => {
                        if (isDestroyed || !this.pond) {
                            return
                        }

                        this.shouldUpdateState = false

                        let editingFileName = this.editingFile.name.slice(
                            0,
                            this.editingFile.name.lastIndexOf('.'),
                        )
                        let editingFileExtension = this.editingFile.name
                            .split('.')
                            .pop()

                        if (editingFileExtension === 'svg') {
                            editingFileExtension = 'png'
                        }

                        const fileNameVersionRegex = /-v(\d+)/

                        if (fileNameVersionRegex.test(editingFileName)) {
                            editingFileName = editingFileName.replace(
                                fileNameVersionRegex,
                                (match, number) => {
                                    const newNumber = Number(number) + 1

                                    return `-v${newNumber}`
                                },
                            )
                        } else {
                            editingFileName += '-v1'
                        }

                        this.pond
                            .addFile(
                                new File(
                                    [croppedImage],
                                    `${editingFileName}.${editingFileExtension}`,
                                    {
                                        type:
                                            this.editingFile.type ===
                                                'image/svg+xml' ||
                                            hasCircleCropper
                                                ? 'image/png'
                                                : this.editingFile.type,
                                        lastModified: new Date().getTime(),
                                    },
                                ),
                            )
                            .then(() => {
                                this.closeEditor()
                            })
                            .catch(() => {
                                this.closeEditor()
                            })
                    })
                },
                hasCircleCropper ? 'image/png' : this.editingFile.type,
            )
        },

        destroyEditor() {
            if (this.editor && typeof this.editor.destroy === 'function') {
                this.editor.destroy()
            }

            this.editor = null
        },

        checkImageAspectRatio(file) {
            if (!automaticallyOpenImageEditorForAspectRatio) {
                return Promise.resolve(true)
            }

            return new Promise((resolve) => {
                const img = new Image()
                const objectUrl = URL.createObjectURL(file)

                img.onload = () => {
                    URL.revokeObjectURL(objectUrl)

                    const imageRatio = img.width / img.height
                    const tolerance = 0.01

                    resolve(
                        Math.abs(
                            imageRatio -
                                automaticallyOpenImageEditorForAspectRatio,
                        ) <= tolerance,
                    )
                }

                img.onerror = () => {
                    URL.revokeObjectURL(objectUrl)

                    resolve(true)
                }

                img.src = objectUrl
            })
        },

        destroy() {
            isDestroyed = true
            this.isInitializing = false

            if (this.isProcessingFiles) {
                this.isProcessingFiles = false
                this.dispatchFormEvent('form-processing-finished')
            }

            this.visibilityObserver?.disconnect()
            this.intersectionObserver?.disconnect()
            this.accessibilityObserver?.disconnect()

            if (pasteTarget) {
                removePasteTarget(pasteTarget)
                pasteTarget = null
            }

            this.destroyEditor()

            if (this.pond) {
                this.pond.destroy()
                // `pond.destroy()` only restores the original input after a timeout,
                // too late for the page snapshot Livewire stores for the back button.
                FilePond.destroy(this.pond.element)
                this.pond = null
            }
        },
    }
}

import am from 'filepond/locale/am-et'
import ar from 'filepond/locale/ar-ar'
import az from 'filepond/locale/az-az'
import ca from 'filepond/locale/ca-ca'
import ckb from 'filepond/locale/ku-ckb'
import cs from 'filepond/locale/cs-cz'
import da from 'filepond/locale/da-dk'
import de from 'filepond/locale/de-de'
import el from 'filepond/locale/el-el'
import en from 'filepond/locale/en-en'
import es from 'filepond/locale/es-es'
import et from 'filepond/locale/et-ee'
import fa from 'filepond/locale/fa_ir'
import fi from 'filepond/locale/fi-fi'
import fr from 'filepond/locale/fr-fr'
import he from 'filepond/locale/he-he'
import hr from 'filepond/locale/hr-hr'
import hu from 'filepond/locale/hu-hu'
import id from 'filepond/locale/id-id'
import it from 'filepond/locale/it-it'
import ja from 'filepond/locale/ja-ja'
import km from 'filepond/locale/km-km'
import ko from 'filepond/locale/ko-kr'
import lt from 'filepond/locale/lt-lt'
import lus from 'filepond/locale/lus-lus'
import lv from 'filepond/locale/lv-lv'
import nb from 'filepond/locale/no_nb'
import nl from 'filepond/locale/nl-nl'
import pl from 'filepond/locale/pl-pl'
import pt from 'filepond/locale/pt-pt'
import pt_BR from 'filepond/locale/pt-br'
import ro from 'filepond/locale/ro-ro'
import ru from 'filepond/locale/ru-ru'
import sk from 'filepond/locale/sk-sk'
import sv from 'filepond/locale/sv_se'
import tr from 'filepond/locale/tr-tr'
import uk from 'filepond/locale/uk-ua'
import vi from 'filepond/locale/vi-vi'
import zh_CN from 'filepond/locale/zh-cn'
import zh_HK from 'filepond/locale/zh-hk'
import zh_TW from 'filepond/locale/zh-tw'

const locales = {
    am,
    ar,
    az,
    ca,
    ckb,
    cs,
    da,
    de,
    el,
    en,
    es,
    et,
    fa,
    fi,
    fr,
    he,
    hr,
    hu,
    id,
    it,
    ja,
    km,
    ko,
    lt,
    lus,
    lv,
    nb,
    nl,
    pl,
    pt,
    pt_BR,
    ro,
    ru,
    sk,
    sv,
    tr,
    uk,
    vi,
    zh_CN,
    zh_HK,
    zh_TW,
}
