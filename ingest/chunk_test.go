package main

import (
	"reflect"
	"strings"
	"testing"
	"unicode/utf8"
)

func TestSplitByHeading(t *testing.T) {
	got := split("Warranty", "Intro.\n\n## Length\nTwo years.\n\nThree for grinders.\n\n## Empty\n\n## Claims\nSend a video.\n")
	want := []chunk{
		{"Warranty", "Intro."},
		{"Warranty > Length", "Two years.\n\nThree for grinders."},
		{"Warranty > Claims", "Send a video."},
	}
	if !reflect.DeepEqual(got, want) {
		t.Errorf("got %+v\nwant %+v", got, want)
	}
}

func TestSplitLongSectionsLoseNothing(t *testing.T) {
	for name, body := range map[string]string{
		"paragraphs":    strings.Repeat(strings.Repeat("word ", 80)+"\n\n", 12),
		"one paragraph": strings.Repeat("café ", 2000),
		"no spaces":     strings.Repeat("é", 5000),
	} {
		t.Run(name, func(t *testing.T) {
			var joined strings.Builder
			chunks := split("T", body)
			for _, c := range chunks {
				if len(c.content) > maxChunkBytes {
					t.Errorf("chunk of %d bytes", len(c.content))
				}
				if !utf8.ValidString(c.content) {
					t.Error("a character was cut in half")
				}
				joined.WriteString(c.content + " ")
			}
			if len(chunks) < 2 {
				t.Errorf("got %d chunks", len(chunks))
			}
			strip := func(s string) string { return strings.Join(strings.Fields(s), "") }
			if strip(joined.String()) != strip(body) {
				t.Error("the text changed")
			}
		})
	}
}
