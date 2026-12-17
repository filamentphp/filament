import type { Page as PageData, Panel } from '../../core/contract'
import { MethodsUrlContext } from '../call-method'
import { DirectSubmissionContext, type PageErrors } from '../direct-form'
import { DisclosureScope } from '../disclosure'
import { PanelLayout } from '../panel-layout'
import { Schema } from '../schema'
import { SimpleLayout } from '../simple-layout'

export interface PageProps {
    panel: Panel
    page: PageData
    errors?: PageErrors
}

/** Every panel page: the panel's layout around the page's schema. */
export default function Page({ panel, page, errors }: PageProps) {
    const Layout = page.simple ? SimpleLayout : PanelLayout
    const direct = 'submitUrl' in page
    const url = direct ? page.submitUrl : page.methodsUrl
    const key = direct
        ? JSON.stringify([
              url,
              Object.entries(page.submitData ?? {}).sort(([left], [right]) =>
                  left.localeCompare(right),
              ),
          ])
        : url

    return (
        <Layout panel={panel} page={page}>
            <MethodsUrlContext.Provider key={key} value={direct ? null : url}>
                <DisclosureScope panelId={panel.id} pageUrl={url}>
                    <DirectSubmissionContext.Provider
                        value={direct ? { page, errors } : null}
                    >
                        <Schema
                            className={
                                page.simple
                                    ? 'fi-simple-page-content'
                                    : undefined
                            }
                            schema={page.schema}
                            layout={page.schemaLayout}
                        />
                    </DirectSubmissionContext.Provider>
                </DisclosureScope>
            </MethodsUrlContext.Provider>
        </Layout>
    )
}
