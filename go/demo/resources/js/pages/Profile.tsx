import { TextInput } from '@filament-hq/ui/react';
import { Form, Link } from '@inertiajs/react';

export default function Profile() {
    return (
        <main className="mx-auto max-w-md px-6 py-12">
            <nav className="mb-6 flex gap-4 text-sm text-gray-600">
                <Link href="/admin">Admin panel</Link>
                <Link href="/app">App panel</Link>
            </nav>
            <h1 className="mb-6 text-xl font-semibold text-gray-950">Edit profile</h1>
            {/* Filament validates on the server, so the browser's own checks stay off. */}
            <Form action="/profile" method="post" noValidate className="grid gap-6">
                {({ errors, processing, recentlySuccessful }) => (
                    <>
                        <TextInput name="name" label="Name" required autocomplete="name" error={errors.name} />
                        <TextInput
                            name="email"
                            label="Email address"
                            type="email"
                            required
                            autocomplete="email"
                            helperText="We only use this for account notifications."
                            error={errors.email}
                        />
                        <TextInput
                            name="website"
                            label="Website"
                            prefix="https://"
                            placeholder="example.com"
                            error={errors.website}
                        />
                        <div className="flex items-center gap-3">
                            <button
                                type="submit"
                                disabled={processing}
                                className="rounded-lg bg-amber-700 px-3 py-2 text-sm font-semibold text-white hover:bg-amber-800 disabled:opacity-70"
                            >
                                Save
                            </button>
                            {recentlySuccessful && <p className="text-sm text-gray-500">Saved.</p>}
                        </div>
                    </>
                )}
            </Form>
        </main>
    );
}
