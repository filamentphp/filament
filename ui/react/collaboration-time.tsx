export function CollaborationTime({ value }: { value: string }) {
    return (
        <time dateTime={value} dir="auto">
            {new Date(value).toLocaleString(undefined, {
                dateStyle: 'medium',
                timeStyle: 'short',
            })}
        </time>
    )
}
