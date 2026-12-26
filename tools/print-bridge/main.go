package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"log"
	"net/http"
	"os"
	"os/signal"
	"strings"
	"syscall"
	"time"

	bridge "selarasa/print-bridge/bridge"
)

const defaultAllowedOrigins = "http://localhost:5173,http://localhost:5174,http://127.0.0.1:5173,http://127.0.0.1:5174,http://selarasa:5173,http://selarasa:5174"

func main() {
	if err := run(os.Args[1:]); err != nil {
		log.Fatalf("print-bridge: %v", err)
	}
}

func run(args []string) error {
	fs := flag.NewFlagSet("print-bridge", flag.ContinueOnError)
	fs.SetOutput(os.Stderr)

	listen := fs.String("listen", envOr("PRINT_BRIDGE_LISTEN", bridge.DefaultListenAddr), "HTTP listen address (bind to loopback by default)")
	token := fs.String("token", os.Getenv("PRINT_BRIDGE_TOKEN"), "Shared token required in X-Bridge-Token (or PRINT_BRIDGE_TOKEN)")
	origins := fs.String("allowed-origins", envOr("PRINT_BRIDGE_ALLOWED_ORIGINS", defaultAllowedOrigins), "Comma-separated allowed browser origins")
	allowLoopback := fs.Bool("allow-loopback", false, "Allow printer targets on loopback (for the local mock printer)")
	allowAnyUSB := fs.Bool("allow-any-usb-path", false, "Allow USB printer paths outside /dev (testing only)")
	dedupeCapacity := fs.Int("dedupe-capacity", 1024, "Maximum remembered job ids")
	dedupeTTL := fs.Duration("dedupe-ttl", bridge.DefaultDedupeTTL, "How long a printed job id is deduplicated")
	timeout := fs.Duration("timeout", 3*time.Second, "TCP/USB printer write timeout")
	mockPrinter := fs.Bool("mock-printer", false, "Start mock ESC/POS printers on the mock ports")
	mockHost := fs.String("mock-host", "127.0.0.1", "Mock printer bind host")
	mockPorts := fs.String("mock-ports", "9101,9102,9103", "Comma-separated mock printer TCP ports")
	mockFault := fs.String("mock-fault", "", "Initial mock faults, e.g. 9102=offline,9103=paper_out")
	showVersion := fs.Bool("version", false, "Print version and exit")

	if err := fs.Parse(args); err != nil {
		return err
	}
	if *showVersion {
		fmt.Printf("%s %s\n", bridge.ServiceName, bridge.Version)
		return nil
	}

	allowedOrigins := splitCSV(*origins)
	policy := bridge.NewSecurityPolicy(*allowLoopback, *allowAnyUSB)

	var mock *bridge.MockRegistry
	if *mockPrinter {
		ports, err := bridge.ParsePortList(*mockPorts)
		if err != nil {
			return err
		}
		faults, err := bridge.ParseMockFaults(*mockFault)
		if err != nil {
			return err
		}
		mock, err = bridge.NewMockRegistry(*mockHost, ports, faults)
		if err != nil {
			return err
		}
		defer mock.Close()
	}

	logger := log.New(os.Stdout, "[print-bridge] ", log.LstdFlags|log.LUTC)
	server, err := bridge.NewServer(bridge.Config{
		Token:          *token,
		AllowedOrigins: allowedOrigins,
		Policy:         policy,
		Writer:         bridge.NewSystemWriter(*timeout),
		Dedupe:         bridge.NewDedupeCache(*dedupeCapacity, *dedupeTTL),
		Mock:           mock,
		Logger:         logger,
	})
	if err != nil {
		return err
	}

	httpServer := &http.Server{
		Addr:              *listen,
		Handler:           server,
		ReadHeaderTimeout: 5 * time.Second,
		ReadTimeout:       15 * time.Second,
		WriteTimeout:      10 * time.Second,
		IdleTimeout:       60 * time.Second,
	}

	errCh := make(chan error, 1)
	go func() {
		logger.Printf("%s %s listening on http://%s (mock=%t allow_loopback=%t)", bridge.ServiceName, bridge.Version, *listen, mock != nil, *allowLoopback)
		if err := httpServer.ListenAndServe(); err != nil && !errors.Is(err, http.ErrServerClosed) {
			errCh <- err
		}
		close(errCh)
	}()

	stop := make(chan os.Signal, 1)
	signal.Notify(stop, syscall.SIGINT, syscall.SIGTERM)
	defer signal.Stop(stop)

	select {
	case sig := <-stop:
		logger.Printf("received %s, shutting down", sig)
	case err := <-errCh:
		if err != nil {
			return err
		}
		return nil
	}

	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	if err := httpServer.Shutdown(ctx); err != nil {
		return err
	}

	return nil
}

func splitCSV(raw string) []string {
	parts := strings.Split(raw, ",")
	out := make([]string, 0, len(parts))
	for _, part := range parts {
		part = strings.TrimSpace(part)
		if part != "" {
			out = append(out, part)
		}
	}

	return out
}

func envOr(key, fallback string) string {
	if value := strings.TrimSpace(os.Getenv(key)); value != "" {
		return value
	}

	return fallback
}
