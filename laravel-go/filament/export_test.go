package filament

// ForgetIcons removes every icon registered with [RegisterIcons], so one test's
// registrations don't reach another's panels.
func ForgetIcons() {
	iconsMutex.Lock()
	defer iconsMutex.Unlock()

	clear(icons)
}
