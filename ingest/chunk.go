package main

import (
	"strings"
	"unicode/utf8"
)

const maxChunkBytes = 1500 // bge-small ignores everything after 512 tokens

type chunk struct {
	heading string
	content string
}

func (c chunk) text() string { return c.heading + "\n" + c.content }

func split(title, body string) []chunk {
	var chunks []chunk
	heading := title
	var section strings.Builder
	flush := func() {
		for _, part := range pack(section.String()) {
			chunks = append(chunks, chunk{heading, part})
		}
		section.Reset()
	}
	for line := range strings.Lines(body) {
		if name, ok := strings.CutPrefix(line, "## "); ok {
			flush()
			heading = title + " > " + strings.TrimSpace(name)
			continue
		}
		section.WriteString(line)
	}
	flush()
	return chunks
}

func pack(text string) []string {
	var parts []string
	var part string
	for paragraph := range strings.SplitSeq(text, "\n\n") {
		paragraph = strings.TrimSpace(paragraph)
		if part != "" && len(part)+2+len(paragraph) > maxChunkBytes {
			parts = append(parts, part)
			part = ""
		}
		for len(paragraph) > maxChunkBytes {
			cut := cutPoint(paragraph)
			parts = append(parts, strings.TrimSpace(paragraph[:cut]))
			paragraph = strings.TrimSpace(paragraph[cut:])
		}
		if part != "" && paragraph != "" {
			part += "\n\n"
		}
		part += paragraph
	}
	if part != "" {
		parts = append(parts, part)
	}
	return parts
}

func cutPoint(s string) int {
	if i := strings.LastIndexAny(s[:maxChunkBytes], " \n"); i > 0 {
		return i
	}
	i := maxChunkBytes
	for !utf8.RuneStart(s[i]) {
		i--
	}
	return i
}
