// Package docs compiles the `go [Laravel Go]` examples in the repository's docs/, so the guide
// can't drift from the API.
//
// The module is named app and has the layout of a Laravel Go application, so the examples import
// app/models and app/tests as an application does. Each example becomes a package of its own in
// _extracted/, which `go vet` then checks. Lines starting with "# " are setup that compiles but
// that the docs site hides, as in the Rust examples. An example without a package clause gets
// "package docs".
package docs

import (
	"bytes"
	"fmt"
	"go/format"
	"io/fs"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strings"
	"testing"
)

// out is where the examples are written. The go command skips directories starting with "_" in
// patterns such as ./..., so the extracted test examples never run.
const out = "_extracted"

// opening matches the opening fence of a Go example, with its indentation inside a list item.
var opening = regexp.MustCompile("^( *)```go(?:[ \\[]|$)")

// example is a Go code block of a docs page.
type example struct {
	page    string // the page, relative to the docs directory
	line    int    // the line of the opening fence
	code    string // the example with its setup lines
	visible string // the example as the docs site shows it
}

func TestDocumentationExamples(t *testing.T) {
	docs := filepath.Join("..", "..", "docs")
	examples := collect(t, docs)
	if len(examples) == 0 {
		t.Fatal("the docs have no Go examples")
	}

	if err := os.RemoveAll(out); err != nil {
		t.Fatal(err)
	}

	args := []string{"vet"}
	for _, e := range examples {
		formatted, err := format.Source([]byte(e.visible))
		if err != nil {
			t.Errorf("%s:%d: the example doesn't parse: %v", e.page, e.line, err)
		} else if string(formatted) != e.visible {
			t.Errorf("%s:%d: the example isn't formatted with gofmt; it should read:\n%s", e.page, e.line, formatted)
		}

		args = append(args, "./"+filepath.ToSlash(write(t, docs, e)))
	}

	// Each package is named, because ./_extracted/... matches none of them.
	cmd := exec.Command("go", args...)
	if output, err := cmd.CombinedOutput(); err != nil {
		t.Fatalf("the docs examples don't compile:\n%s", output)
	}
}

// collect returns the Go examples of every page in the docs directory.
func collect(t *testing.T, docs string) []example {
	var examples []example

	err := filepath.WalkDir(docs, func(path string, d fs.DirEntry, err error) error {
		if err != nil {
			return err
		}
		// The site's build in dist/ holds copies of the pages without their setup lines.
		switch {
		case d.IsDir() && (d.Name() == "node_modules" || d.Name() == "public" || d.Name() == "dist" || strings.HasPrefix(d.Name(), ".")) && path != docs:
			return filepath.SkipDir
		case d.IsDir() || filepath.Ext(path) != ".md":
			return nil
		}

		text, err := os.ReadFile(path)
		if err != nil {
			return err
		}
		page, _ := filepath.Rel(docs, path)
		examples = append(examples, extract(t, filepath.ToSlash(page), string(text))...)

		return nil
	})
	if err != nil {
		t.Fatal(err)
	}

	return examples
}

// extract returns the Go examples of a page. A fence inside a list item is indented, so each line
// loses the indentation of its fence.
func extract(t *testing.T, page, text string) []example {
	var examples []example
	var current *example
	var indent string

	for number, line := range strings.Split(text, "\n") {
		switch {
		case current == nil:
			if match := opening.FindStringSubmatch(line); match != nil {
				current, indent = &example{page: page, line: number + 1}, match[1]
			}
		case strings.HasPrefix(strings.TrimSpace(line), "```"):
			examples = append(examples, *current)
			current = nil
		default:
			line = strings.TrimPrefix(line, indent)
			if line == "#" || strings.HasPrefix(line, "# ") {
				current.code += strings.TrimPrefix(strings.TrimPrefix(line, "#"), " ") + "\n"
			} else {
				current.code += line + "\n"
				current.visible += line + "\n"
			}
		}
	}
	if current != nil {
		t.Errorf("%s:%d: the Go fence isn't closed", page, current.line)
	}

	return examples
}

// write writes an example to a package of its own, and returns its directory. A line directive
// makes the compiler report errors at the line of the docs page.
func write(t *testing.T, docs string, e example) string {
	name := strings.NewReplacer("/", "_", "-", "_", ".md", "").Replace(e.page)
	dir := filepath.Join(out, fmt.Sprintf("%s_%d", name, e.line))
	if err := os.MkdirAll(dir, 0o755); err != nil {
		t.Fatal(err)
	}

	page, err := filepath.Abs(filepath.Join(docs, e.page))
	if err != nil {
		t.Fatal(err)
	}

	var source bytes.Buffer
	if !strings.HasPrefix(e.code, "package ") {
		source.WriteString("package docs\n\n")
	}
	fmt.Fprintf(&source, "//line %s:%d\n%s", page, e.line+1, e.code)

	file := "example.go"
	if pkg, _, _ := strings.Cut(strings.TrimPrefix(e.code, "package "), "\n"); strings.HasSuffix(pkg, "_test") {
		file = "example_test.go"
	}
	if err := os.WriteFile(filepath.Join(dir, file), source.Bytes(), 0o644); err != nil {
		t.Fatal(err)
	}

	return dir
}
