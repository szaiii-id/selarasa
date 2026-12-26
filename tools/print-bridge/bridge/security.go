package bridge

import (
	"context"
	"errors"
	"fmt"
	"net"
	"path"
	"strconv"
	"strings"
	"time"
)

var (
	ErrForbiddenTarget = errors.New("forbidden printer target")
	ErrInvalidTarget   = errors.New("invalid printer target")
)

// Target describes where a print job should be written.
type Target struct {
	Connection string
	Host       string
	Port       int
	USBPath    string
}

// String returns a redacted label suitable for logs and API responses.
func (t Target) String() string {
	if t.Connection == "usb" {
		return "usb:" + t.USBPath
	}

	return fmt.Sprintf("tcp:%s:%d", t.Host, t.Port)
}

// SecurityPolicy validates printer targets to prevent SSRF from a malicious
// web page or compromised POS session.
type SecurityPolicy struct {
	AllowLoopback   bool
	AllowAnyUSBPath bool
	LookupIP        func(ctx context.Context, host string) ([]net.IP, error)
	LookupTimeout   time.Duration
}

// NewSecurityPolicy returns the default restrictive policy.
func NewSecurityPolicy(allowLoopback, allowAnyUSBPath bool) *SecurityPolicy {
	return &SecurityPolicy{
		AllowLoopback:   allowLoopback,
		AllowAnyUSBPath: allowAnyUSBPath,
		LookupIP: func(ctx context.Context, host string) ([]net.IP, error) {
			return net.DefaultResolver.LookupIP(ctx, "ip", host)
		},
		LookupTimeout: 2 * time.Second,
	}
}

// IsAllowedIP reports whether ip is a private LAN address. Loopback is only
// allowed when AllowLoopback is enabled (for the mock printer and local dev).
func (p *SecurityPolicy) IsAllowedIP(ip net.IP) bool {
	if ip == nil {
		return false
	}

	if v4 := ip.To4(); v4 != nil {
		ip = v4
	}

	if ip.IsLoopback() {
		return p.AllowLoopback
	}

	if ip.IsUnspecified() || ip.IsLinkLocalUnicast() || ip.IsLinkLocalMulticast() || ip.IsMulticast() {
		return false
	}

	return ip.IsPrivate()
}

// ValidateTarget normalizes and validates a target from request headers.
func (p *SecurityPolicy) ValidateTarget(ctx context.Context, target Target) (Target, error) {
	connection := strings.ToLower(strings.TrimSpace(target.Connection))
	if connection == "" {
		connection = "network"
	}

	switch connection {
	case "network", "tcp":
		connection = "network"
		host := strings.TrimSpace(target.Host)
		if host == "" {
			return Target{}, fmt.Errorf("%w: printer host is required", ErrInvalidTarget)
		}

		if len(host) > 255 || strings.ContainsAny(host, " \t\r\n/@#") {
			return Target{}, fmt.Errorf("%w: printer host is invalid", ErrInvalidTarget)
		}

		if target.Port == 0 {
			target.Port = 9100
		}

		if target.Port < 1 || target.Port > 65535 {
			return Target{}, fmt.Errorf("%w: printer port must be between 1 and 65535", ErrInvalidTarget)
		}

		ips, err := p.resolve(ctx, host)
		if err != nil {
			return Target{}, fmt.Errorf("%w: cannot resolve printer host", ErrInvalidTarget)
		}

		if len(ips) == 0 {
			return Target{}, fmt.Errorf("%w: printer host has no address", ErrInvalidTarget)
		}

		for _, ip := range ips {
			if !p.IsAllowedIP(ip) {
				return Target{}, fmt.Errorf("%w: printer host %s is outside the allowed private network", ErrForbiddenTarget, host)
			}
		}

		return Target{Connection: "network", Host: host, Port: target.Port}, nil

	case "usb":
		usbPath := strings.TrimSpace(target.USBPath)
		if usbPath == "" {
			return Target{}, fmt.Errorf("%w: printer USB path is required", ErrInvalidTarget)
		}

		if len(usbPath) > 255 || !strings.HasPrefix(usbPath, "/") {
			return Target{}, fmt.Errorf("%w: printer USB path must be absolute", ErrInvalidTarget)
		}

		cleaned := path.Clean(usbPath)
		if cleaned != usbPath || strings.Contains(usbPath, "..") {
			return Target{}, fmt.Errorf("%w: printer USB path is invalid", ErrInvalidTarget)
		}

		if !p.AllowAnyUSBPath && !strings.HasPrefix(cleaned, "/dev/") {
			return Target{}, fmt.Errorf("%w: printer USB path must be under /dev", ErrForbiddenTarget)
		}

		return Target{Connection: "usb", USBPath: cleaned}, nil

	default:
		return Target{}, fmt.Errorf("%w: connection must be network or usb", ErrInvalidTarget)
	}
}

func (p *SecurityPolicy) resolve(ctx context.Context, host string) ([]net.IP, error) {
	trimmed := strings.Trim(host, "[]")
	if ip := net.ParseIP(trimmed); ip != nil {
		return []net.IP{ip}, nil
	}

	if p.LookupIP == nil {
		return net.LookupIP(host)
	}

	lookupCtx := ctx
	cancel := func() {}
	if p.LookupTimeout > 0 {
		lookupCtx, cancel = context.WithTimeout(ctx, p.LookupTimeout)
	}
	defer cancel()

	return p.LookupIP(lookupCtx, trimmed)
}

// ParsePort parses the X-Printer-Port header. Empty means the default 9100.
func ParsePort(raw string) (int, error) {
	raw = strings.TrimSpace(raw)
	if raw == "" {
		return 9100, nil
	}

	port, err := strconv.Atoi(raw)
	if err != nil || port < 1 || port > 65535 {
		return 0, fmt.Errorf("%w: printer port must be between 1 and 65535", ErrInvalidTarget)
	}

	return port, nil
}
