import DOMPurify from 'dompurify'
import { lazy, type ReactNode, Suspense } from 'react'

import type { TagsInputFieldProps } from '../core/contract'
import { useField } from './component-methods'
import { FieldWrapper, fieldWrapperSettings } from './field-wrapper'
import { withInputAttributes } from './input-attributes'
import { InputWrapper, inputClassName } from './input-wrapper'
import { LoadingIndicator } from './loading-indicator'
import { useTranslations } from './translations'

const TagsInputControl = lazy(async () => ({
    default: (await import('./tags-input-control')).TagsInputControl,
}))

type Props = TagsInputFieldProps & { slots?: Record<string, ReactNode> }

/** A tag as it shows, with its prefix and suffix, which aren't part of the value. */
export function tagText(
    {
        tagPrefix,
        tagSuffix,
    }: Pick<TagsInputFieldProps, 'tagPrefix' | 'tagSuffix'>,
    tag: string,
) {
    return `${tagPrefix ?? ''}${tag}${tagSuffix ?? ''}`
}

export function TagsInputField(props: Props) {
    const field = useField(props)
    const t = useTranslations()
    const { slots, name, label, required, disabled } = props
    const tags = Array.isArray(field.value)
        ? field.value.filter((tag): tag is string => typeof tag === 'string')
        : []
    const className = inputClassName(
        props,
        !!slots?.prefixActions,
        !!slots?.suffixActions,
    )

    return (
        <FieldWrapper
            {...fieldWrapperSettings(props, slots)}
            {...{ name, label, required, disabled, field }}
            helperText={props.helperText}
            // The input for a new tag isn't required, so the label says so.
            announceRequired
            className="fi-fo-tags-input-wrp"
        >
            <InputWrapper
                {...props}
                prefixActions={slots?.prefixActions}
                suffixActions={slots?.suffixActions}
                className={['fi-fo-tags-input', field.disabled && 'fi-disabled']
                    .filter(Boolean)
                    .join(' ')}
                render={(wrapper) => (
                    <div
                        {...withInputAttributes(props.extraAttributes, {
                            ...wrapper,
                            role: 'group',
                            'aria-label': label,
                        })}
                    />
                )}
            >
                <Suspense
                    fallback={
                        <div
                            className="fi-fo-tags-input-loading"
                            role="status"
                            aria-label={t('filament::loading.label')}
                            aria-busy="true"
                        >
                            {props.loadingPlaceholder ? (
                                <span
                                    inert
                                    className={className}
                                    dangerouslySetInnerHTML={{
                                        __html: DOMPurify.sanitize(
                                            props.loadingPlaceholder,
                                        ),
                                    }}
                                />
                            ) : (
                                <>
                                    <span
                                        className={`${className} fi-fo-tags-input-placeholder`}
                                        aria-hidden="true"
                                    >
                                        {props.placeholder}
                                    </span>
                                    {!!tags.length && (
                                        <div
                                            className="fi-badge-list fi-fo-tags-input-tags-ctn"
                                            aria-hidden="true"
                                        >
                                            {tags.map((tag, index) => (
                                                <span
                                                    key={`${tag}-${index}`}
                                                    className="fi-badge"
                                                >
                                                    {tagText(props, tag)}
                                                </span>
                                            ))}
                                        </div>
                                    )}
                                </>
                            )}
                            <LoadingIndicator />
                        </div>
                    }
                >
                    <TagsInputControl
                        props={props}
                        field={field}
                        tags={tags}
                        className={className}
                    />
                </Suspense>
                {/* Direct forms read the tags from the form state under this name. */}
                <input
                    type="hidden"
                    name={name}
                    value=""
                    disabled={field.disabled}
                />
            </InputWrapper>
        </FieldWrapper>
    )
}
