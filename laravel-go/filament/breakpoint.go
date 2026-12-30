package filament

// Breakpoint is the minimum viewport width at which a responsive layout applies.
type Breakpoint string

const (
	// BreakpointDefault applies at every viewport width.
	BreakpointDefault Breakpoint = "default"
	// BreakpointSm applies from 40rem.
	BreakpointSm Breakpoint = "sm"
	// BreakpointMd applies from 48rem.
	BreakpointMd Breakpoint = "md"
	// BreakpointLg applies from 64rem.
	BreakpointLg Breakpoint = "lg"
	// BreakpointXl applies from 80rem.
	BreakpointXl Breakpoint = "xl"
	// BreakpointTwoXl applies from 96rem.
	BreakpointTwoXl Breakpoint = "2xl"
)

func (b Breakpoint) valid() bool {
	switch b {
	case BreakpointDefault, BreakpointSm, BreakpointMd, BreakpointLg, BreakpointXl, BreakpointTwoXl:
		return true
	}

	return false
}
