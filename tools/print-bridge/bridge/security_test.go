package bridge

import (
	"context"
	"errors"
	"net"
	"testing"
)

func TestSecurityPolicyNetworkTargets(t *testing.T) {
	ctx := context.Background()
	policy := NewSecurityPolicy(false, false)

	cases := []struct {
		name    string
		target  Target
		wantErr error
	}{
		{
			name:    "rfc1918 allowed",
			target:  Target{Connection: "network", Host: "192.168.1.50", Port: 9100},
			wantErr: nil,
		},
		{
			name:    "ten network allowed",
			target:  Target{Connection: "network", Host: "10.1.2.3", Port: 9100},
			wantErr: nil,
		},
		{
			name:    "172 network allowed",
			target:  Target{Connection: "network", Host: "172.16.4.2", Port: 9100},
			wantErr: nil,
		},
		{
			name:    "ipv6 unique local allowed",
			target:  Target{Connection: "network", Host: "fd00::1", Port: 9100},
			wantErr: nil,
		},
		{
			name:    "loopback blocked by default",
			target:  Target{Connection: "network", Host: "127.0.0.1", Port: 9100},
			wantErr: ErrForbiddenTarget,
		},
		{
			name:    "public blocked",
			target:  Target{Connection: "network", Host: "8.8.8.8", Port: 9100},
			wantErr: ErrForbiddenTarget,
		},
		{
			name:    "metadata blocked",
			target:  Target{Connection: "network", Host: "169.254.169.254", Port: 80},
			wantErr: ErrForbiddenTarget,
		},
		{
			name:    "invalid port",
			target:  Target{Connection: "network", Host: "192.168.1.2", Port: 70000},
			wantErr: ErrInvalidTarget,
		},
	}

	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			_, err := policy.ValidateTarget(ctx, tc.target)
			if tc.wantErr == nil && err != nil {
				t.Fatalf("unexpected error: %v", err)
			}
			if tc.wantErr != nil && !errors.Is(err, tc.wantErr) {
				t.Fatalf("expected %v, got %v", tc.wantErr, err)
			}
		})
	}
}

func TestSecurityPolicyAllowsLoopbackWhenEnabled(t *testing.T) {
	policy := NewSecurityPolicy(true, false)

	target, err := policy.ValidateTarget(context.Background(), Target{Connection: "network", Host: "127.0.0.1", Port: 0})
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	if target.Port != 9100 {
		t.Fatalf("default port should be 9100, got %d", target.Port)
	}
}

func TestSecurityPolicyResolvesHostnames(t *testing.T) {
	policy := NewSecurityPolicy(false, false)
	policy.LookupIP = func(ctx context.Context, host string) ([]net.IP, error) {
		if host == "printer.local" {
			return []net.IP{net.ParseIP("192.168.1.20")}, nil
		}
		return []net.IP{net.ParseIP("10.0.0.5"), net.ParseIP("8.8.8.8")}, nil
	}

	if _, err := policy.ValidateTarget(context.Background(), Target{Connection: "network", Host: "printer.local"}); err != nil {
		t.Fatalf("private hostname should be allowed: %v", err)
	}
	if _, err := policy.ValidateTarget(context.Background(), Target{Connection: "network", Host: "mixed.local"}); !errors.Is(err, ErrForbiddenTarget) {
		t.Fatalf("hostname resolving to any public ip must be rejected, got %v", err)
	}
}

func TestSecurityPolicyUSBPaths(t *testing.T) {
	policy := NewSecurityPolicy(false, false)

	target, err := policy.ValidateTarget(context.Background(), Target{Connection: "usb", USBPath: "/dev/usb/lp0"})
	if err != nil || target.USBPath != "/dev/usb/lp0" {
		t.Fatalf("expected valid USB target, got %+v err=%v", target, err)
	}

	if _, err := policy.ValidateTarget(context.Background(), Target{Connection: "usb", USBPath: "/tmp/printer"}); !errors.Is(err, ErrForbiddenTarget) {
		t.Fatalf("usb path outside /dev should be forbidden, got %v", err)
	}
	if _, err := policy.ValidateTarget(context.Background(), Target{Connection: "usb", USBPath: "/dev/../etc/passwd"}); !errors.Is(err, ErrInvalidTarget) {
		t.Fatalf("traversal path should be invalid, got %v", err)
	}

	testingPolicy := NewSecurityPolicy(false, true)
	if _, err := testingPolicy.ValidateTarget(context.Background(), Target{Connection: "usb", USBPath: "/tmp/printer"}); err != nil {
		t.Fatalf("allow-any-usb-path should allow temp path: %v", err)
	}
}
