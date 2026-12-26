package bridge

import (
	"context"
	"crypto/subtle"
	"encoding/json"
	"errors"
	"io"
	"log"
	"net/http"
	"regexp"
	"strings"
	"time"
)

const (
	ServiceName       = "selarasa-print-bridge"
	Version           = "1.0.0"
	MaxBodyBytes      = 256 * 1024
	DefaultListenAddr = "127.0.0.1:9199"
	DefaultDedupeTTL  = 5 * time.Minute
)

var jobIDPattern = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$`)

var allowedRequestHeaders = []string{
	"Content-Type",
	"X-Bridge-Token",
	"X-Job-Id",
	"X-Printer-Connection",
	"X-Printer-Host",
	"X-Printer-Port",
	"X-Printer-Usb-Path",
}

// Config wires the bridge HTTP server.
type Config struct {
	Token          string
	AllowedOrigins []string
	Policy         *SecurityPolicy
	Writer         PrinterWriter
	Dedupe         *DedupeCache
	Mock           *MockRegistry
	Logger         *log.Logger
	Now            func() time.Time
}

// Server implements the local print bridge HTTP API.
type Server struct {
	token          string
	allowedOrigins map[string]struct{}
	policy         *SecurityPolicy
	writer         PrinterWriter
	dedupe         *DedupeCache
	mock           *MockRegistry
	logger         *log.Logger
	now            func() time.Time
	mux            *http.ServeMux
}

// NewServer builds a bridge server. Token is mandatory.
func NewServer(cfg Config) (*Server, error) {
	if strings.TrimSpace(cfg.Token) == "" {
		return nil, errors.New("print bridge token is required (--token or PRINT_BRIDGE_TOKEN)")
	}
	if cfg.Policy == nil {
		cfg.Policy = NewSecurityPolicy(false, false)
	}
	if cfg.Writer == nil {
		cfg.Writer = NewSystemWriter(3 * time.Second)
	}
	if cfg.Dedupe == nil {
		cfg.Dedupe = NewDedupeCache(1024, DefaultDedupeTTL)
	}
	if cfg.Logger == nil {
		cfg.Logger = log.Default()
	}
	if cfg.Now == nil {
		cfg.Now = time.Now
	}

	server := &Server{
		token:          cfg.Token,
		allowedOrigins: make(map[string]struct{}),
		policy:         cfg.Policy,
		writer:         cfg.Writer,
		dedupe:         cfg.Dedupe,
		mock:           cfg.Mock,
		logger:         cfg.Logger,
		now:            cfg.Now,
		mux:            http.NewServeMux(),
	}

	for _, origin := range cfg.AllowedOrigins {
		normalized := normalizeOrigin(origin)
		if normalized != "" {
			server.allowedOrigins[normalized] = struct{}{}
		}
	}

	server.mux.HandleFunc("GET /health", server.handleHealth)
	server.mux.HandleFunc("POST /print", server.handlePrint)
	server.mux.HandleFunc("GET /mock/printers", server.handleMockPrinters)
	server.mux.HandleFunc("POST /mock/printers/{port}/fault", server.handleMockFault)

	return server, nil
}

// ServeHTTP applies strict CORS/PNA checks before routing.
func (s *Server) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	origin := strings.TrimSpace(r.Header.Get("Origin"))
	originAllowed := false

	if origin != "" {
		_, originAllowed = s.allowedOrigins[normalizeOrigin(origin)]
		w.Header().Add("Vary", "Origin")
		if !originAllowed {
			writeError(w, http.StatusForbidden, "origin_not_allowed", "This origin is not allowed to call the print bridge.")
			return
		}
		w.Header().Set("Access-Control-Allow-Origin", origin)
	}

	if r.Method == http.MethodOptions {
		if origin == "" {
			writeError(w, http.StatusBadRequest, "origin_required", "The Origin header is required for preflight requests.")
			return
		}

		w.Header().Set("Access-Control-Allow-Methods", "GET, POST, OPTIONS")
		w.Header().Set("Access-Control-Allow-Headers", strings.Join(allowedRequestHeaders, ", "))
		w.Header().Set("Access-Control-Max-Age", "600")
		if strings.EqualFold(r.Header.Get("Access-Control-Request-Private-Network"), "true") {
			w.Header().Set("Access-Control-Allow-Private-Network", "true")
			w.Header().Set("Access-Control-Allow-Local-Network", "true")
		}
		w.WriteHeader(http.StatusNoContent)
		return
	}

	s.mux.ServeHTTP(w, r)
}

func (s *Server) handleHealth(w http.ResponseWriter, r *http.Request) {
	writeJSON(w, http.StatusOK, map[string]any{
		"ok":             true,
		"service":        ServiceName,
		"version":        Version,
		"max_body_bytes": MaxBodyBytes,
		"mock_printers":  s.mock != nil,
	})
}

func (s *Server) handlePrint(w http.ResponseWriter, r *http.Request) {
	if !s.authorized(r) {
		writeError(w, http.StatusUnauthorized, "unauthorized", "A valid X-Bridge-Token header is required.")
		return
	}

	jobID := strings.TrimSpace(r.Header.Get("X-Job-Id"))
	if !jobIDPattern.MatchString(jobID) {
		writeError(w, http.StatusBadRequest, "invalid_job_id", "X-Job-Id is required and must be 1-128 safe characters.")
		return
	}

	if cached, ok := s.dedupe.Get(jobID); ok {
		writeJSON(w, http.StatusOK, map[string]any{
			"ok":           true,
			"job_id":       jobID,
			"bytes":        cached.Bytes,
			"target":       cached.Target,
			"deduplicated": true,
		})
		return
	}

	if r.ContentLength > MaxBodyBytes {
		writeError(w, http.StatusRequestEntityTooLarge, "payload_too_large", "Print data exceeds the 256 KB limit.")
		return
	}

	body := http.MaxBytesReader(w, r.Body, MaxBodyBytes)
	data, err := io.ReadAll(body)
	if err != nil {
		var tooLarge *http.MaxBytesError
		if errors.As(err, &tooLarge) {
			writeError(w, http.StatusRequestEntityTooLarge, "payload_too_large", "Print data exceeds the 256 KB limit.")
			return
		}
		writeError(w, http.StatusBadRequest, "invalid_body", "Unable to read the print payload.")
		return
	}
	if len(data) == 0 {
		writeError(w, http.StatusBadRequest, "empty_payload", "The print payload is empty.")
		return
	}

	port, err := ParsePort(r.Header.Get("X-Printer-Port"))
	if err != nil {
		writeError(w, http.StatusBadRequest, "invalid_target", err.Error())
		return
	}

	target, err := s.policy.ValidateTarget(r.Context(), Target{
		Connection: r.Header.Get("X-Printer-Connection"),
		Host:       r.Header.Get("X-Printer-Host"),
		Port:       port,
		USBPath:    r.Header.Get("X-Printer-Usb-Path"),
	})
	if err != nil {
		status := http.StatusBadRequest
		code := "invalid_target"
		if errors.Is(err, ErrForbiddenTarget) {
			status = http.StatusForbidden
			code = "forbidden_target"
		}
		writeError(w, status, code, err.Error())
		return
	}

	ctx, cancel := context.WithTimeout(r.Context(), 5*time.Second)
	defer cancel()

	if err := s.writer.Write(ctx, target, data); err != nil {
		s.logger.Printf("print job %s failed for %s: %v", jobID, target.String(), err)
		writeError(w, http.StatusBadGateway, "printer_error", "The printer could not be reached or rejected the job.")
		return
	}

	targetLabel := target.String()
	written := len(data)
	s.dedupe.Put(DedupeEntry{
		JobID:    jobID,
		Bytes:    written,
		Target:   targetLabel,
		StoredAt: s.now(),
	})

	s.logger.Printf("print job %s printed %d bytes to %s", jobID, written, targetLabel)

	writeJSON(w, http.StatusOK, map[string]any{
		"ok":           true,
		"job_id":       jobID,
		"bytes":        written,
		"target":       targetLabel,
		"deduplicated": false,
	})
}

func (s *Server) handleMockPrinters(w http.ResponseWriter, r *http.Request) {
	if !s.authorized(r) {
		writeError(w, http.StatusUnauthorized, "unauthorized", "A valid X-Bridge-Token header is required.")
		return
	}
	if s.mock == nil {
		writeError(w, http.StatusNotFound, "mock_disabled", "Mock printers are not enabled.")
		return
	}

	writeJSON(w, http.StatusOK, map[string]any{
		"ok":       true,
		"printers": s.mock.Snapshots(),
	})
}

func (s *Server) handleMockFault(w http.ResponseWriter, r *http.Request) {
	if !s.authorized(r) {
		writeError(w, http.StatusUnauthorized, "unauthorized", "A valid X-Bridge-Token header is required.")
		return
	}
	if s.mock == nil {
		writeError(w, http.StatusNotFound, "mock_disabled", "Mock printers are not enabled.")
		return
	}

	port, err := ParsePort(r.PathValue("port"))
	if err != nil || r.PathValue("port") == "" {
		writeError(w, http.StatusBadRequest, "invalid_port", "A valid mock printer port is required.")
		return
	}

	printer, ok := s.mock.Get(port)
	if !ok {
		writeError(w, http.StatusNotFound, "mock_printer_not_found", "No mock printer is listening on that port.")
		return
	}

	var req struct {
		Fault    string `json:"fault"`
		Offline  *bool  `json:"offline"`
		PaperOut *bool  `json:"paper_out"`
	}
	if err := json.NewDecoder(http.MaxBytesReader(w, r.Body, 4096)).Decode(&req); err != nil {
		writeError(w, http.StatusBadRequest, "invalid_body", "Expected JSON {\"fault\":\"none|offline|paper_out\"}.")
		return
	}

	fault := strings.ToLower(strings.TrimSpace(req.Fault))
	if fault == "" {
		switch {
		case req.Offline != nil && *req.Offline:
			fault = MockFaultOffline
		case req.PaperOut != nil && *req.PaperOut:
			fault = MockFaultPaperOut
		default:
			fault = MockFaultNone
		}
	}
	if fault == "none" {
		fault = MockFaultNone
	}
	if fault != MockFaultNone && fault != MockFaultOffline && fault != MockFaultPaperOut {
		writeError(w, http.StatusBadRequest, "invalid_fault", "Fault must be none, offline or paper_out.")
		return
	}

	if err := printer.SetFault(fault); err != nil {
		writeError(w, http.StatusInternalServerError, "mock_fault_error", err.Error())
		return
	}

	snapshot := printer.Snapshot()
	writeJSON(w, http.StatusOK, map[string]any{
		"ok":      true,
		"printer": snapshot,
	})
}

func (s *Server) authorized(r *http.Request) bool {
	token := strings.TrimSpace(r.Header.Get("X-Bridge-Token"))
	if token == "" {
		auth := strings.TrimSpace(r.Header.Get("Authorization"))
		if len(auth) > 7 && strings.EqualFold(auth[:7], "Bearer ") {
			token = strings.TrimSpace(auth[7:])
		}
	}
	if token == "" {
		return false
	}

	return subtle.ConstantTimeCompare([]byte(token), []byte(s.token)) == 1
}

func normalizeOrigin(origin string) string {
	return strings.ToLower(strings.TrimRight(strings.TrimSpace(origin), "/"))
}

func writeJSON(w http.ResponseWriter, status int, payload any) {
	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.Header().Set("Cache-Control", "no-store")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(payload)
}

func writeError(w http.ResponseWriter, status int, code, message string) {
	writeJSON(w, status, map[string]any{
		"ok":      false,
		"code":    code,
		"message": message,
	})
}
