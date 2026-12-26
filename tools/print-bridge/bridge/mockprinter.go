package bridge

import (
	"errors"
	"fmt"
	"io"
	"net"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"
)

const (
	MockFaultNone     = ""
	MockFaultOffline  = "offline"
	MockFaultPaperOut = "paper_out"
)

// MockJob is one raw stream received by a mock printer.
type MockJob struct {
	ReceivedAt time.Time `json:"received_at"`
	Receipt    Receipt   `json:"receipt"`
	Discarded  bool      `json:"discarded"`
}

// MockPrinterSnapshot is the JSON shape exposed by GET /mock/printers.
type MockPrinterSnapshot struct {
	Port      int       `json:"port"`
	Listen    string    `json:"listen"`
	Fault     string    `json:"fault"`
	Listening bool      `json:"listening"`
	Jobs      []MockJob `json:"jobs"`
}

// MockPrinter is a TCP server that behaves like a raw ESC/POS network printer.
type MockPrinter struct {
	host     string
	port     int
	mu       sync.Mutex
	fault    string
	listener net.Listener
	closed   bool
	jobs     []MockJob
	wg       sync.WaitGroup
}

// NewMockPrinter constructs a mock printer. Call Start to bind the socket.
func NewMockPrinter(host string, port int, initialFault string) (*MockPrinter, error) {
	if host == "" {
		host = "127.0.0.1"
	}
	if port < 1 || port > 65535 {
		return nil, fmt.Errorf("mock printer port %d is invalid", port)
	}
	if initialFault != MockFaultNone && initialFault != MockFaultOffline && initialFault != MockFaultPaperOut {
		return nil, fmt.Errorf("unknown mock fault %q", initialFault)
	}

	return &MockPrinter{
		host:  host,
		port:  port,
		fault: initialFault,
		jobs:  make([]MockJob, 0),
	}, nil
}

// Port returns the configured TCP port.
func (p *MockPrinter) Port() int { return p.port }

// Start binds the configured port unless the printer is offline.
func (p *MockPrinter) Start() error {
	p.mu.Lock()
	defer p.mu.Unlock()

	if p.closed {
		return errors.New("mock printer is closed")
	}
	if p.fault == MockFaultOffline {
		return nil
	}
	if p.listener != nil {
		return nil
	}

	return p.listenLocked()
}

func (p *MockPrinter) listenLocked() error {
	ln, err := net.Listen("tcp", net.JoinHostPort(p.host, strconv.Itoa(p.port)))
	if err != nil {
		return fmt.Errorf("listen mock printer %d: %w", p.port, err)
	}

	p.listener = ln
	p.wg.Add(1)
	go p.acceptLoop(ln)

	return nil
}

func (p *MockPrinter) acceptLoop(ln net.Listener) {
	defer p.wg.Done()

	for {
		conn, err := ln.Accept()
		if err != nil {
			if errors.Is(err, net.ErrClosed) {
				return
			}
			continue
		}

		go p.handleConn(conn)
	}
}

func (p *MockPrinter) handleConn(conn net.Conn) {
	defer conn.Close()

	p.mu.Lock()
	fault := p.fault
	p.mu.Unlock()

	if fault == MockFaultOffline {
		return
	}

	_ = conn.SetReadDeadline(time.Now().Add(2 * time.Second))
	data, err := io.ReadAll(io.LimitReader(conn, 512*1024))
	if len(data) == 0 || (err != nil && len(data) == 0) {
		return
	}

	job := MockJob{
		ReceivedAt: time.Now().UTC(),
		Receipt:    DecodeEscPos(data),
		Discarded:  fault == MockFaultPaperOut,
	}

	p.mu.Lock()
	if !job.Discarded {
		p.jobs = append(p.jobs, job)
		if len(p.jobs) > 100 {
			p.jobs = p.jobs[len(p.jobs)-100:]
		}
	}
	p.mu.Unlock()
}

// SetFault switches the simulated fault and starts/stops the listener so an
// offline printer produces a real connection refused error for the bridge.
func (p *MockPrinter) SetFault(fault string) error {
	if fault != MockFaultNone && fault != MockFaultOffline && fault != MockFaultPaperOut {
		return fmt.Errorf("unknown mock fault %q", fault)
	}

	p.mu.Lock()
	defer p.mu.Unlock()

	if p.closed {
		return errors.New("mock printer is closed")
	}

	p.fault = fault

	if fault == MockFaultOffline {
		if p.listener != nil {
			_ = p.listener.Close()
			p.listener = nil
		}
		return nil
	}

	if p.listener == nil {
		return p.listenLocked()
	}

	return nil
}

// Snapshot returns the current state for the mock control API.
func (p *MockPrinter) Snapshot() MockPrinterSnapshot {
	p.mu.Lock()
	defer p.mu.Unlock()

	jobs := make([]MockJob, len(p.jobs))
	copy(jobs, p.jobs)

	return MockPrinterSnapshot{
		Port:      p.port,
		Listen:    net.JoinHostPort(p.host, strconv.Itoa(p.port)),
		Fault:     p.fault,
		Listening: p.listener != nil,
		Jobs:      jobs,
	}
}

// Close stops the listener and waits for its accept loop.
func (p *MockPrinter) Close() {
	p.mu.Lock()
	if p.closed {
		p.mu.Unlock()
		return
	}
	p.closed = true
	ln := p.listener
	p.listener = nil
	p.mu.Unlock()

	if ln != nil {
		_ = ln.Close()
	}
	p.wg.Wait()
}

// MockRegistry owns the three optional mock printers.
type MockRegistry struct {
	printers map[int]*MockPrinter
	order    []int
}

// NewMockRegistry creates and starts mock printers on the requested host/ports.
func NewMockRegistry(host string, ports []int, faults map[int]string) (*MockRegistry, error) {
	registry := &MockRegistry{printers: make(map[int]*MockPrinter)}

	for _, port := range ports {
		printer, err := NewMockPrinter(host, port, faults[port])
		if err != nil {
			registry.Close()
			return nil, err
		}
		if err := printer.Start(); err != nil {
			registry.Close()
			return nil, err
		}
		registry.printers[port] = printer
		registry.order = append(registry.order, port)
	}

	sort.Ints(registry.order)

	return registry, nil
}

// Get returns a printer by port.
func (r *MockRegistry) Get(port int) (*MockPrinter, bool) {
	printer, ok := r.printers[port]

	return printer, ok
}

// Snapshots returns all printers ordered by port.
func (r *MockRegistry) Snapshots() []MockPrinterSnapshot {
	out := make([]MockPrinterSnapshot, 0, len(r.order))

	for _, port := range r.order {
		if printer, ok := r.printers[port]; ok {
			out = append(out, printer.Snapshot())
		}
	}

	return out
}

// Close stops every mock printer.
func (r *MockRegistry) Close() {
	for _, printer := range r.printers {
		printer.Close()
	}
}

// ParseMockFaults parses "9102=offline,9103=paper_out".
func ParseMockFaults(raw string) (map[int]string, error) {
	faults := make(map[int]string)
	raw = strings.TrimSpace(raw)
	if raw == "" {
		return faults, nil
	}

	for _, part := range strings.Split(raw, ",") {
		part = strings.TrimSpace(part)
		if part == "" {
			continue
		}

		pair := strings.SplitN(part, "=", 2)
		if len(pair) != 2 {
			return nil, fmt.Errorf("invalid --mock-fault entry %q, expected port=fault", part)
		}

		port, err := strconv.Atoi(strings.TrimSpace(pair[0]))
		if err != nil || port < 1 || port > 65535 {
			return nil, fmt.Errorf("invalid --mock-fault port in %q", part)
		}

		fault := strings.ToLower(strings.TrimSpace(pair[1]))
		if fault != MockFaultOffline && fault != MockFaultPaperOut {
			return nil, fmt.Errorf("invalid --mock-fault value %q (use offline or paper_out)", part)
		}

		faults[port] = fault
	}

	return faults, nil
}

// ParsePortList parses "9101,9102,9103".
func ParsePortList(raw string) ([]int, error) {
	ports := make([]int, 0)

	for _, part := range strings.Split(raw, ",") {
		part = strings.TrimSpace(part)
		if part == "" {
			continue
		}

		port, err := strconv.Atoi(part)
		if err != nil || port < 1 || port > 65535 {
			return nil, fmt.Errorf("invalid mock printer port %q", part)
		}
		ports = append(ports, port)
	}

	if len(ports) == 0 {
		return nil, errors.New("at least one mock printer port is required")
	}

	return ports, nil
}
