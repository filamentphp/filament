// Components ship without CSS. Panels load a theme built on `@filament-hq/ui/theme.css`, and
// app pages that use them import `@filament-hq/ui/components.css` from the app's own CSS.
export type {
    NavigationItem,
    Page,
    Panel,
    SchemaComponent,
    SectionProps,
    TextProps,
} from '../core/contract'
export { Schema, Section, Text } from './schema'
export { TextInput, type TextInputProps } from './text-input'
