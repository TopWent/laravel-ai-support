package main

import (
	"strings"
	"unicode/utf8"
)

const maxChunkBytes = 900 // bge-small ignores everything after 512 tokens

type chunk struct {
	heading string
	content string
}

func (c chunk) text() string { return c.heading + "\n" + c.content }

func split(title, body string) []chunk {
	var chunks []chunk
	heading, name := title, ""
	var section strings.Builder
	flush := func() {
		if strings.TrimSpace(section.String()) == "" {
			section.WriteString(name)
		}
		for _, part := range pack(section.String()) {
			chunks = append(chunks, chunk{heading: heading, content: part})
		}
		section.Reset()
	}
	body = strings.ReplaceAll(body, "\r\n", "\n")
	for line := range strings.Lines(body) {
		if rest, ok := strings.CutPrefix(line, "## "); ok {
			flush()
			name = strings.TrimSpace(rest)
			heading = title + " > " + name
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
