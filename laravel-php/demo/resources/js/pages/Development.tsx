import { Head, Link } from '@inertiajs/react';

export default function Development() {
    return (
        <>
            <Head title="Filament · Laravel PHP" />
            <main className="fi-development">
                <p className="fi-development-eyebrow">Filament · Laravel PHP</p>
                <h1>Ready for development</h1>
                <p>Laravel, Inertia and the shared React frontend are connected.</p>
                <p className="fi-development-note">
                    This is a development harness. <Link href="/admin">Open the admin panel</Link> to explore panels and
                    schemas.
                </p>
            </main>
        </>
    );
}
