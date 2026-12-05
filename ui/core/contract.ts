// The data that the Rust and Go packages send to the frontend as Inertia props.

/** The panel a page belongs to, sent as the `panel` prop. */
export interface Panel {
    id: string
    path: string
    brandName: string
}
