/**
 * Capell Admin — drop files on the media page to upload them to the current site.
 *
 * Drops that land in an open window or a file field belong to that field (the
 * Upload files and Replace file windows), so they are left alone: uploading
 * them here as well would add the same file twice. The overlay stays hidden
 * while a window is open.
 */
const OWNED_DROP_TARGETS = '.fi-modal, .filepond--root, input[type="file"]'

export function isOwnedDropTarget(target) {
    return Boolean(target?.closest?.(OWNED_DROP_TARGETS))
}

export function hasOpenModal(root) {
    return Boolean(root?.querySelector?.('.fi-modal.fi-modal-open'))
}

export default function capellMediaDropUpload() {
    return {
        dragging: false,
        uploading: false,

        carriesFiles(event) {
            return Array.from(event.dataTransfer?.types ?? []).includes('Files')
        },

        handles(event) {
            return (
                this.carriesFiles(event) &&
                !isOwnedDropTarget(event.target) &&
                !hasOpenModal(globalThis.document)
            )
        },

        dragOver(event) {
            if (!this.handles(event)) {
                this.dragging = false

                return
            }

            event.preventDefault()
            this.dragging = true
        },

        dragLeave(event) {
            if (!event.relatedTarget) {
                this.dragging = false
            }
        },

        drop(event) {
            this.dragging = false

            if (!this.handles(event)) {
                return
            }

            event.preventDefault()

            const files = event.dataTransfer?.files ?? []

            if (files.length === 0 || this.uploading) {
                return
            }

            this.uploading = true
            this.$wire.uploadMultiple(
                'droppedFiles',
                files,
                () =>
                    this.$wire
                        .uploadDroppedFiles()
                        .finally(() => (this.uploading = false)),
                () => {
                    this.uploading = false
                    this.$wire.reportFailedDrop()
                },
            )
        },
    }
}
