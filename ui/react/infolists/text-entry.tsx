import { Entry, type EntryComponentProps } from './entry'

/** Displays a labelled value as plain text. */
export function TextEntry(props: EntryComponentProps) {
    return <Entry {...props} renderState={String} />
}
