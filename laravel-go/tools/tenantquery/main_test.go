package main

import (
	"testing"

	"golang.org/x/tools/go/analysis/analysistest"
)

func TestOnlyFilamentQueryEntryPointsRequireIndividualReasons(t *testing.T) {
	analysistest.Run(t, analysistest.TestData(), analyzer, filament+"/...", "app/filament")
}
