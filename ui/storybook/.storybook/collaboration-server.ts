import { Server } from '@hocuspocus/server'
import type { Plugin } from 'vite'
import * as Y from 'yjs'

// A Hocuspocus server for the collaborative rich editor stories, on
// Storybook's own port at `/collaboration`. It only relays and keeps Yjs
// updates in memory. Saved drafts and publishing stay with the host.
export function collaborationServer(): Plugin {
    return {
        name: 'filament-storybook-collaboration',
        apply: 'serve',
        configureServer(vite) {
            const documents = new Map<string, Uint8Array>()
            const server = new Server({
                quiet: true,
                stopOnSignals: false,
                // A host would issue a short-lived signed grant for one
                // document after checking access, and verify it here.
                async onAuthenticate({ token, documentName }) {
                    if (!token || !documentName.startsWith('stories.'))
                        throw new Error('Unauthorized')
                },
                async onLoadDocument({ documentName, document }) {
                    const state = documents.get(documentName)
                    if (state) Y.applyUpdate(document, state)
                },
                async onStoreDocument({ documentName, document }) {
                    documents.set(documentName, Y.encodeStateAsUpdate(document))
                },
            })

            // Storybook runs Vite as middleware on its own HTTP server.
            const hmr = vite.config.server.hmr
            const http =
                vite.httpServer ??
                (typeof hmr === 'object' ? hmr.server : undefined)
            http?.on('upgrade', (request, socket, head) => {
                if (request.url?.split('?')[0] === '/collaboration')
                    server.httpServer.emit('upgrade', request, socket, head)
            })
        },
    }
}
