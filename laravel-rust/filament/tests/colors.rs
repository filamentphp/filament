//! Configuration checks for stylesheet registrations, before any request runs.

use std::panic;

use filament::{ColorRegistration, Page};

#[test]
fn malformed_and_duplicate_registrations_are_rejected() {
    for name in ["", "Navy", "1navy", "navy blue", "bad; color:red", "navy\n"] {
        assert!(panic::catch_unwind(|| ColorRegistration::single(name)).is_err());
    }

    for shades in [vec![], vec![100, 100], vec![1001]] {
        assert!(panic::catch_unwind(|| ColorRegistration::palette("brand", shades)).is_err());
    }

    assert!(
        panic::catch_unwind(|| {
            Page::new("colors").colors([
                ColorRegistration::single("navy"),
                ColorRegistration::pair("navy"),
            ])
        })
        .is_err()
    );
}
