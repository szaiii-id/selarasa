package bridge

import (
	"bytes"
	"fmt"
	"strings"
)

// Receipt is the human-readable interpretation of an ESC/POS byte stream.
type Receipt struct {
	Bytes       int      `json:"bytes"`
	Init        bool     `json:"init"`
	Cut         bool     `json:"cut"`
	DrawerPulse bool     `json:"drawer_pulse"`
	Lines       []string `json:"lines"`
	Text        string   `json:"text"`
}

// DecodeEscPos parses the subset of ESC/POS emitted by SelaRasa so the mock
// printer and tests can inspect what would have been printed.
func DecodeEscPos(data []byte) Receipt {
	receipt := Receipt{
		Bytes: len(data),
		Lines: make([]string, 0),
	}

	var current bytes.Buffer
	var bold bool

	flushLine := func() {
		line := strings.TrimRight(current.String(), " \t")
		receipt.Lines = append(receipt.Lines, line)
		current.Reset()
	}

	appendText := func(b byte) {
		if bold && b >= 0x20 && b <= 0x7e {
			// Bold is rendered as plain text in the mock preview.
		}
		current.WriteByte(b)
	}

	for i := 0; i < len(data); i++ {
		b := data[i]

		if b == 0x1b {
			if i+1 >= len(data) {
				break
			}
			cmd := data[i+1]
			switch cmd {
			case '@':
				receipt.Init = true
				i++
				continue
			case 'E':
				if i+2 < len(data) {
					bold = data[i+2] != 0
					i += 2
					continue
				}
				i++
				continue
			case 'a':
				if i+2 < len(data) {
					i += 2
					continue
				}
				i++
				continue
			case 'd':
				if i+2 < len(data) {
					for n := 0; n < int(data[i+2]); n++ {
						flushLine()
					}
					i += 2
					continue
				}
				i++
				continue
			case 'p':
				if i+4 < len(data) {
					receipt.DrawerPulse = true
					i += 4
					continue
				}
				i++
				continue
			case '!', 't':
				if i+2 < len(data) {
					i += 2
					continue
				}
				i++
				continue
			default:
				i++
				continue
			}
		}

		if b == 0x1d {
			if i+1 >= len(data) {
				break
			}
			cmd := data[i+1]
			if cmd == 'V' && i+2 < len(data) {
				receipt.Cut = true
				mode := data[i+2]
				if (mode == 65 || mode == 66) && i+3 < len(data) {
					i += 3
				} else {
					i += 2
				}
				continue
			}
			i++
			continue
		}

		switch b {
		case '\n':
			flushLine()
		case '\r':
			// Ignore CR; the backend emits LF line endings.
		case '\t':
			for n := 0; n < 4; n++ {
				current.WriteByte(' ')
			}
		default:
			if b >= 0x20 && b <= 0x7e {
				appendText(b)
			}
		}
	}

	if current.Len() > 0 {
		flushLine()
	}

	receipt.Text = strings.Join(receipt.Lines, "\n")

	return receipt
}

// String renders a compact summary for logs.
func (r Receipt) String() string {
	return fmt.Sprintf("bytes=%d init=%t cut=%t drawer=%t lines=%d", r.Bytes, r.Init, r.Cut, r.DrawerPulse, len(r.Lines))
}
