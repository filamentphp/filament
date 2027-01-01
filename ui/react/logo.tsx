import { createContext, useContext, useState } from 'react'

import type { Panel } from '../core/contract'
import { useTranslations } from './translations'

type Branding = Pick<Panel, 'brandName' | 'brandLogo' | 'darkModeBrandLogo'>

/** The branding of the panel that renders the page. */
export const BrandingContext = createContext<Branding | undefined>(undefined)

/**
 * The panel's logo for each appearance, or its brand name when it has none or
 * the image fails to load. Only the current appearance's logo is displayed, so
 * screen readers announce the brand once. Without `panel`, it shows the
 * branding of the panel that renders the page.
 */
export function Logo({ panel }: { panel?: Branding }) {
    const t = useTranslations()
    const [failed, setFailed] = useState<string[]>([])
    const context = useContext(BrandingContext)
    const branding = panel ?? context

    if (!branding) return null

    const usable = (url?: string) =>
        url && !failed.includes(url) ? url : undefined
    const light = usable(branding.brandLogo)
    const dark = usable(branding.darkModeBrandLogo)

    const image = (url: string, appearance?: 'light' | 'dark') => (
        <img
            key={appearance ?? 'both'}
            src={url}
            alt={t('filament-panels::layout.logo.alt', {
                name: branding.brandName,
            })}
            className={['fi-logo-img', appearance && `fi-logo-${appearance}`]
                .filter(Boolean)
                .join(' ')}
            onError={() => setFailed((urls) => [...urls, url])}
        />
    )

    if (!dark) return light ? image(light) : branding.brandName

    return (
        <>
            {light ? (
                image(light, 'light')
            ) : (
                <span className="fi-logo-light">{branding.brandName}</span>
            )}
            {image(dark, 'dark')}
        </>
    )
}
