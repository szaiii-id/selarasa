package bridge

import (
	"strings"
	"testing"
)

func TestDecodeEscPos(t *testing.T) {
	stream := []byte("\x1b@\x1bE\x01\x1ba\x01KOPI SUSU\x1bE\x00\n")
	stream = append(stream, []byte("2 x 25.000\n")...)
	stream = append(stream, []byte("\x1bp\x00\x19\xfa\x1bd\x03\x1dV\x00")...)

	receipt := DecodeEscPos(stream)

	if !receipt.Init {
		t.Fatal("expected init flag")
	}
	if !receipt.DrawerPulse {
		t.Fatal("expected drawer pulse")
	}
	if !receipt.Cut {
		t.Fatal("expected cut")
	}
	if receipt.Bytes != len(stream) {
		t.Fatalf("bytes=%d want %d", receipt.Bytes, len(stream))
	}

	joined := strings.Join(receipt.Lines, "|")
	if !strings.Contains(joined, "KOPI SUSU") || !strings.Contains(joined, "2 x 25.000") {
		t.Fatalf("decoded text missing content: %q", joined)
	}
	if strings.Contains(joined, "\x1b") || strings.Contains(joined, "\x1d") {
		t.Fatalf("control bytes leaked into decoded lines: %q", joined)
	}
}

func TestDecodeEscPosHandlesCutWithFeedParameter(t *testing.T) {
	receipt := DecodeEscPos([]byte("\x1b@TES\n\x1dV\x42\x05"))

	if !receipt.Init || !receipt.Cut {
		t.Fatalf("expected init and cut: %+v", receipt)
	}
	if len(receipt.Lines) == 0 || receipt.Lines[0] != "TES" {
		t.Fatalf("unexpected lines: %#v", receipt.Lines)
	}
}
