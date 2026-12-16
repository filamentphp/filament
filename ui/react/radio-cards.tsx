import { Radio, RadioGroup, RadioIndicator } from '@ui-sdk/react/radio'
import type { ReactNode } from 'react'

import { useField } from './component-methods'

export interface RadioCardsProps {
    name: string
    label: string
    prefix?: string
    hint?: ReactNode
    disabled: boolean
    options: { value: string; label: string; description?: ReactNode }[]
}

export function RadioCards({
    name,
    label,
    prefix,
    hint,
    disabled,
    options,
}: RadioCardsProps) {
    const field = useField({ name, live: null })

    return (
        <div className="fi-fo-radio-cards">
            <div className="fi-fo-radio-cards-header">
                <span id={field.id} dir="auto">
                    {prefix && <small>{prefix}</small>}
                    {label}
                </span>
                {hint && <small id={field.descriptionId}>{hint}</small>}
            </div>
            <RadioGroup
                aria-labelledby={field.id}
                aria-describedby={hint ? field.descriptionId : undefined}
                className="fi-fo-radio"
                value={typeof field.value === 'string' ? field.value : null}
                disabled={disabled}
                onValueChange={field.commit}
            >
                {options.map((option) => (
                    <label key={option.value} className="fi-fo-radio-label">
                        <Radio value={option.value} className="fi-radio-input">
                            <RadioIndicator />
                        </Radio>
                        <span className="fi-fo-radio-label-text">
                            <span>{option.label}</span>
                            {option.description && (
                                <bdi className="fi-fo-radio-label-description">
                                    {option.description}
                                </bdi>
                            )}
                        </span>
                    </label>
                ))}
            </RadioGroup>
        </div>
    )
}
