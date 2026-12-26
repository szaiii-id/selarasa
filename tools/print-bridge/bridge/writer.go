package bridge

import (
	"context"
	"errors"
	"fmt"
	"io"
	"net"
	"os"
	"strconv"
	"time"
)

// PrinterWriter writes raw ESC/POS bytes to a validated target.
type PrinterWriter interface {
	Write(ctx context.Context, target Target, data []byte) error
}

// SystemWriter writes network targets over TCP and USB targets to a device file.
type SystemWriter struct {
	Timeout time.Duration
}

// NewSystemWriter returns a writer with a safe default timeout.
func NewSystemWriter(timeout time.Duration) *SystemWriter {
	if timeout <= 0 {
		timeout = 3 * time.Second
	}

	return &SystemWriter{Timeout: timeout}
}

func (w *SystemWriter) Write(ctx context.Context, target Target, data []byte) error {
	switch target.Connection {
	case "usb":
		return w.writeUSB(target, data)
	case "network":
		return w.writeNetwork(ctx, target, data)
	default:
		return fmt.Errorf("unsupported printer connection %q", target.Connection)
	}
}

func (w *SystemWriter) writeNetwork(ctx context.Context, target Target, data []byte) error {
	dialer := &net.Dialer{Timeout: w.Timeout}
	address := net.JoinHostPort(target.Host, strconv.Itoa(target.Port))

	conn, err := dialer.DialContext(ctx, "tcp", address)
	if err != nil {
		return fmt.Errorf("connect printer: %w", err)
	}
	defer conn.Close()

	deadline, ok := ctx.Deadline()
	if !ok {
		deadline = time.Now().Add(w.Timeout)
	}
	if err := conn.SetDeadline(deadline); err != nil {
		return fmt.Errorf("configure printer connection: %w", err)
	}

	written := 0
	for written < len(data) {
		n, err := conn.Write(data[written:])
		written += n
		if err != nil {
			return fmt.Errorf("write printer: %w", err)
		}
		if n == 0 {
			return io.ErrShortWrite
		}
	}

	if tcp, ok := conn.(*net.TCPConn); ok {
		_ = tcp.CloseWrite()
	}

	return nil
}

func (w *SystemWriter) writeUSB(target Target, data []byte) error {
	file, err := os.OpenFile(target.USBPath, os.O_WRONLY, 0)
	if err != nil {
		return fmt.Errorf("open usb printer: %w", err)
	}
	defer file.Close()

	written, err := file.Write(data)
	if err != nil {
		return fmt.Errorf("write usb printer: %w", err)
	}
	if written != len(data) {
		return errors.Join(io.ErrShortWrite, fmt.Errorf("wrote %d of %d bytes", written, len(data)))
	}

	return nil
}
