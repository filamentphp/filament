use laravel::config::filesystems::{Filesystems, LocalDisk};
use laravel::config::{self, Env};

#[config::section]
fn filesystems(env: &Env) -> Filesystems {
    let mut filesystems = Filesystems::from_env(env);

    // Private demo images, which the images page shows through temporary URLs.
    filesystems.add_disk(
        "images",
        LocalDisk::new("resources/images").mount("/demo-images"),
    );

    filesystems
}
