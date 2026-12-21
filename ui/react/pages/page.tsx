import type { Page as PageData, Panel } from '../../core/contract'
import { MethodsUrlContext } from '../call-method'
import { DisclosureScope } from '../disclosure'
import { PageHeader, PanelLayout } from '../panel-layout'
import { Schema } from '../schema'
import { SimpleLayout } from '../simple-layout'

export interface PageProps {
    panel: Panel
    page: PageData
}

/** Every panel page: the panel's layout around the page's schema. */
export default function Page({ panel, page }: PageProps) {
    const Layout = page.simple ? SimpleLayout : PanelLayout
    const content = (
        <Schema
            className={page.simple ? 'fi-simple-page-content' : undefined}
            schema={page.schema}
            layout={page.schemaLayout}
        />
    )

    return (
        <Layout panel={panel} page={page}>
            <MethodsUrlContext.Provider
                key={page.methodsUrl}
                value={page.methodsUrl}
            >
                <DisclosureScope panelId={panel.id} pageUrl={page.methodsUrl}>
                    {page.simple ? (
                        content
                    ) : (
                        <>
                            <PageHeader page={page} />
                            <div className="fi-page-content">{content}</div>
                        </>
                    )}
                </DisclosureScope>
            </MethodsUrlContext.Provider>
        </Layout>
    )
}
