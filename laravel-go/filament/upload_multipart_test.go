package filament_test

import (
	"bytes"
	"encoding/xml"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"net/url"
	"path"
	"strings"
	"sync"
	"testing"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/laraveltest"

	"github.com/filamentphp/filament-laravel-go"
)

const (
	partBytes = 5 << 20
	firstPart = `<Part><PartNumber>1</PartNumber><Size>5242880</Size><ETag>"first"</ETag></Part>`
	lastPart  = `<Part><PartNumber>2</PartNumber><Size>5</Size><ETag>"last"</ETag></Part>`
)

func multipartDocuments() *filament.Upload {
	return documents().TemporaryDisk("s3").Direct(true).MaxSize(8 << 10).ChunkSize(partBytes >> 10).AcceptedFileTypes("application/pdf")
}

func multipartClient(t *testing.T, upload *filament.Upload, handle http.HandlerFunc) *laraveltest.Client {
	t.Helper()

	var lock sync.Mutex
	var key string
	server := httptest.NewServer(http.HandlerFunc(func(response http.ResponseWriter, request *http.Request) {
		lock.Lock()
		defer lock.Unlock()
		query := request.URL.Query()
		if path.Dir(request.URL.Path) != "/service/receipts/filament-uploads" {
			t.Errorf("unexpected S3 key %q", request.URL.Path)
		}
		if request.Method != http.MethodPut && !strings.Contains(request.Header.Get("Authorization"), "/eu-west-1/s3/aws4_request") {
			t.Error("missing signed S3 request in the configured region")
		}
		if request.Method == http.MethodPost && query.Has("uploads") {
			if request.Header.Get("Content-Type") != "application/pdf" {
				t.Error("expected the configured PDF content type for previews")
			}
			if request.Header.Get("X-Amz-Server-Side-Encryption") != "aws:kms" ||
				request.Header.Get("X-Amz-Server-Side-Encryption-Aws-Kms-Key-Id") != "alias/uploads" ||
				request.Header.Get("X-Amz-Server-Side-Encryption-Bucket-Key-Enabled") != "true" ||
				request.Header.Get("X-Amz-Storage-Class") != "STANDARD_IA" {
				t.Error("expected the disk's encryption and storage class at initiation")
			}
			key = request.URL.Path
			_, _ = io.WriteString(response, `<InitiateMultipartUploadResult><UploadId>multipart+/id</UploadId></InitiateMultipartUploadResult>`)

			return
		}
		if request.URL.Path != key || (request.Method != http.MethodGet || query.Has("uploadId")) && query.Get("uploadId") != "multipart+/id" {
			t.Error("expected the key and upload ID issued at initiation")
		}
		handle(response, request)
	}))
	t.Cleanup(server.Close)
	configuration := laraveltest.Config()
	configuration.Filesystems.Disks["s3"] = config.S3Disk{
		Bucket: "receipts", Region: "eu-west-1", Endpoint: server.URL + "/service", PathStyle: true,
		ServerSideEncryption: "aws:kms", KMSKeyID: "alias/uploads", BucketKeyEnabled: true, StorageClass: "STANDARD_IA",
		Credentials: config.AWSCredentials{AccessKeyID: "test", SecretAccessKey: "test", SessionToken: "session"},
	}

	return laraveltest.New(t, laravel.Options{
		Config: configuration, Packages: []laravel.Package{uploadPanel("admin", upload), uploadPanel("staff", upload)},
	}).FreezeSecond()
}

func TestUploadsSignPartsAndPublishTheValidatedS3Object(t *testing.T) {
	var first, last, completed []byte
	client := multipartClient(t, multipartDocuments().ExpiresAfter(time.Minute), func(response http.ResponseWriter, request *http.Request) {
		query := request.URL.Query()
		switch {
		case request.Method == http.MethodPut:
			if query.Get("X-Amz-Signature") == "" || query.Get("X-Amz-Expires") != "300" || query.Get("X-Amz-Security-Token") != "session" || !strings.HasPrefix(query.Get("X-Amz-Credential"), "test/") {
				t.Error("expected a short-lived signed URL using disk credentials")
			}
			contents, err := io.ReadAll(request.Body)
			if err != nil {
				t.Error(err)
			}
			switch query.Get("partNumber") {
			case "1":
				first = contents
			case "2":
				last = contents
			default:
				t.Error("unexpected part number")
			}
		case request.Method == http.MethodGet && query.Has("uploadId"):
			_, _ = io.WriteString(response, `<ListPartsResult>`+firstPart+lastPart+`</ListPartsResult>`)
		case request.Method == http.MethodPost:
			var body struct {
				Part []struct {
					PartNumber int
					ETag       string
				}
			}
			if err := xml.NewDecoder(request.Body).Decode(&body); err != nil || len(body.Part) != 2 ||
				body.Part[0].PartNumber != 1 || body.Part[0].ETag != `"first"` || body.Part[1].PartNumber != 2 || body.Part[1].ETag != `"last"` {
				t.Errorf("expected ordered ETags from S3, got %+v, %v", body, err)
			}
			completed = append(first, last...)
			_, _ = io.WriteString(response, `<CompleteMultipartUploadResult/>`)
		case request.Method == http.MethodGet:
			response.Header().Set("Content-Type", "image/png")
			response.(http.Flusher).Flush()
			_, _ = response.Write(completed)
		default:
			t.Errorf("unexpected %s request", request.Method)
		}
	})
	client.WithHeader("X-Filament-Upload", "sign").PostJSON(methodsURL, map[string]any{"component": "form.reference", "size": 512}).AssertOK().
		AssertJSON(map[string]any{"headers": map[string]string{
			"X-Amz-Server-Side-Encryption":                    "aws:kms",
			"X-Amz-Server-Side-Encryption-Aws-Kms-Key-Id":     "alias/uploads",
			"X-Amz-Server-Side-Encryption-Bucket-Key-Enabled": "true",
			"X-Amz-Storage-Class":                             "STANDARD_IA",
		}})
	start := client.WithHeader("X-Filament-Upload", "start")
	start.PostJSON(methodsURL, map[string]any{"component": "form.reference", "size": 8<<20 + 1}).AssertStatus(http.StatusRequestEntityTooLarge)
	response := start.PostJSON(methodsURL, map[string]any{"component": "form.reference", "size": partBytes + 5}).AssertOK()
	ticket := response.JSON[map[string]string]()["ticket"]
	response.AssertExactJSON(map[string]string{"ticket": ticket}).AssertDontSee("multipart+/id")
	sign := client.WithHeader("X-Filament-Upload", "sign-part")
	for _, number := range []any{nil, 0, -1, 3, 1.5, "1"} {
		sign.PostJSON(methodsURL, map[string]any{"component": "form.reference", "ticket": ticket, "partNumber": number}).AssertUnprocessable()
	}
	firstBytes := make([]byte, partBytes)
	copy(firstBytes, "%PDF-1.7\n")
	for index, contents := range [][]byte{firstBytes, []byte("%%EOF")} {
		response := sign.PostJSON(methodsURL, map[string]any{"component": "form.reference", "ticket": ticket, "partNumber": index + 1}).AssertOK()
		signed := response.JSON[signedUpload]()
		response.AssertExactJSON(map[string]any{"url": signed.URL, "headers": map[string]string{}})
		signed.put(t, contents)
	}
	response = client.WithHeader("X-Filament-Upload", "complete").PostJSON(methodsURL, map[string]any{"component": "form.reference", "ticket": ticket}).AssertCreated()
	file := response.JSON[filament.UploadFile]()
	want := map[string]any{"reference": file.Reference, "size": partBytes + 5, "mimeType": "application/pdf"}
	response.AssertExactJSON(want)
	lookup := file.Reference
	metadata(client, methodsURL, "form.reference", lookup).AssertOK().AssertExactJSON(want)
	metadata(client.Travel(time.Minute), methodsURL, "form.reference", lookup).AssertNotFound()
}

func TestUploadsBindMultipartOperationsToAnAuthorizedOneHourTicket(t *testing.T) {
	owner := "member"
	upload := multipartDocuments().ChunkSize(5 << 20).MaxSize(1000 * (5 << 20)).
		ScopeUsing(func(*filament.Context) (string, error) { return owner, nil }).
		ResolveExistingUsing(func(*filament.Context, string) (string, error) {
			t.Error("ticket reached the existing file resolver")

			return "", nil
		})
	client := multipartClient(t, upload, func(response http.ResponseWriter, request *http.Request) {
		if request.Method != http.MethodDelete {
			t.Errorf("got %s, want DELETE", request.Method)
		}
		response.WriteHeader(http.StatusNoContent)
	})
	sign := client.WithHeader("X-Filament-Upload", "sign")
	sign.PostJSON(methodsURL, map[string]any{"component": "form.reference", "size": 5 << 30}).AssertOK()
	sign.PostJSON(methodsURL, map[string]any{"component": "form.reference", "size": (5 << 30) + 1}).AssertStatus(http.StatusRequestEntityTooLarge)
	start := client.WithHeader("X-Filament-Upload", "start")
	ticket := start.PostJSON(methodsURL, map[string]any{"component": "form.reference", "size": 1000 * (5 << 30)}).AssertOK().JSON[map[string]string]()["ticket"]
	body := map[string]any{"component": "form.reference", "ticket": ticket, "partNumber": 1000}
	metadata(client, methodsURL, "form.reference", ticket).AssertNotFound()
	metadata(client, methodsURL, "form.reference", strings.Replace(ticket, "stage:", "tmp:", 1)).AssertNotFound()
	client.WithHeader("X-Filament-Upload", "finish").PostJSON(methodsURL, body).AssertNotFound()
	for _, operation := range []string{"sign-part", "complete", "abort"} {
		request := client.WithHeader("X-Filament-Upload", operation)
		owner = ""
		request.PostJSON(methodsURL, body).AssertForbidden()
		owner = "different"
		request.PostJSON(methodsURL, body).AssertNotFound()
		owner = "member"
		request.PostJSON("/staff/edit", body).AssertNotFound()
		request.PostJSON("/admin/other", body).AssertNotFound()
		request.PostJSON(methodsURL, map[string]any{"component": "form.sibling", "ticket": ticket, "partNumber": 1000}).AssertNotFound()
		request.PostJSON(methodsURL, map[string]any{"component": "form.reference", "ticket": ticket + "x"}).AssertNotFound()
	}
	client.WithHeader("X-Filament-Upload", "abort").PostJSON(methodsURL, map[string]any{"component": "form.reference", "ticket": ticket}).AssertNoContent()
	body["ticket"] = start.PostJSON(methodsURL, map[string]any{"component": "form.reference", "size": 1000 * (5 << 30)}).AssertOK().JSON[map[string]string]()["ticket"]
	client.Travel(time.Hour - time.Second)
	part := client.WithHeader("X-Filament-Upload", "sign-part").PostJSON(methodsURL, body).AssertOK().JSON[signedUpload]()
	link, err := url.Parse(part.URL)
	if err != nil || link.Query().Get("X-Amz-Expires") != "1" || link.Query().Get("partNumber") != "1000" {
		t.Error("expected a one-second signature for part 1000")
	}
	client.Travel(time.Second)
	for _, operation := range []string{"sign-part", "complete", "abort"} {
		client.WithHeader("X-Filament-Upload", operation).PostJSON(methodsURL, body).AssertNotFound()
	}
}

func TestUploadsRejectInvalidS3PartListingsBeforeCompletion(t *testing.T) {
	for _, listing := range []string{
		firstPart, firstPart + lastPart + lastPart, lastPart + firstPart, firstPart + firstPart,
		strings.Replace(firstPart, "5242880", "5242879", 1) + lastPart,
		firstPart + strings.Replace(lastPart, "5", "6", 1),
		firstPart + strings.Replace(lastPart, `"last"`, " ", 1),
		firstPart + lastPart + `<IsTruncated>true</IsTruncated>`,
	} {
		client := multipartClient(t, multipartDocuments(), func(response http.ResponseWriter, request *http.Request) {
			if request.Method != http.MethodGet || !request.URL.Query().Has("uploadId") {
				t.Error("expected only ListParts")
			}
			_, _ = fmt.Fprintf(response, `<ListPartsResult>%s</ListPartsResult>`, listing)
		})
		ticket := client.WithHeader("X-Filament-Upload", "start").PostJSON(methodsURL, map[string]any{"component": "form.reference", "size": partBytes + 5}).AssertOK().JSON[map[string]string]()
		ticket["component"] = "form.reference"
		client.WithHeader("X-Filament-Upload", "complete").PostJSON(methodsURL, ticket).AssertUnprocessable()
	}
}

func TestUploadsRecoverLostCompletionResponsesWithoutRenewingTheReference(t *testing.T) {
	modified := time.Date(2026, 4, 8, 12, 0, 0, 0, time.UTC)
	document := make([]byte, partBytes+5)
	copy(document, "%PDF-1.7\n")
	copy(document[partBytes:], "%%EOF")
	accepted := true
	upload := multipartDocuments().ExpiresAfter(time.Minute).AcceptUsing(func(_ *filament.Context, contents []byte, mimeType string) (bool, error) {
		return accepted && bytes.Equal(contents, document) && mimeType == "application/pdf", nil
	})
	attempt := 0
	client := multipartClient(t, upload, func(response http.ResponseWriter, request *http.Request) {
		if request.URL.Query().Has("uploadId") {
			if request.Method == http.MethodGet {
				attempt++
				if attempt <= 2 {
					_, _ = io.WriteString(response, `<ListPartsResult>`+firstPart+lastPart+`</ListPartsResult>`)

					return
				}
			} else if attempt == 1 {
				_, _ = io.WriteString(response, `<CompleteMultipartUploadResult/>`)

				return
			}
			response.WriteHeader(http.StatusNotFound)
			_, _ = io.WriteString(response, `<Error><Code>NoSuchUpload</Code></Error>`)

			return
		}
		response.Header().Set("Last-Modified", modified.Format(http.TimeFormat))
		_, _ = response.Write(document)
	})
	client.TravelTo(modified.Add(-time.Minute))
	ticket := client.WithHeader("X-Filament-Upload", "start").PostJSON(methodsURL, map[string]any{"component": "form.reference", "size": len(document)}).AssertOK().JSON[map[string]string]()
	ticket["component"] = "form.reference"
	client.TravelTo(modified)
	complete := client.WithHeader("X-Filament-Upload", "complete")
	complete.PostJSON(methodsURL, ticket).AssertCreated()
	client.Travel(30 * time.Second)
	complete.PostJSON(methodsURL, ticket).AssertCreated()
	accepted = false
	complete.PostJSON(methodsURL, ticket).AssertUnprocessable()
	accepted = true
	recovered := complete.PostJSON(methodsURL, ticket).AssertCreated().JSON[filament.UploadFile]()
	lookup := recovered.Reference
	metadata(client, methodsURL, "form.reference", lookup).AssertOK()
	metadata(client.Travel(30*time.Second), methodsURL, "form.reference", lookup).AssertNotFound()
	complete.PostJSON(methodsURL, ticket).AssertNotFound()
}

func TestUploadsDistinguishAbortedObjectsFromTransientStorageFailures(t *testing.T) {
	for _, status := range []int{http.StatusNotFound, http.StatusServiceUnavailable} {
		client := multipartClient(t, multipartDocuments(), func(response http.ResponseWriter, request *http.Request) {
			if request.URL.Query().Has("uploadId") {
				response.WriteHeader(http.StatusNotFound)
				_, _ = io.WriteString(response, `<Error><Code>NoSuchUpload</Code></Error>`)

				return
			}
			response.WriteHeader(status)
		})
		ticket := client.WithHeader("X-Filament-Upload", "start").PostJSON(methodsURL, map[string]any{"component": "form.reference", "size": partBytes + 5}).AssertOK().JSON[map[string]string]()
		ticket["component"] = "form.reference"
		result := client.WithHeader("X-Filament-Upload", "complete").PostJSON(methodsURL, ticket)
		if status == http.StatusNotFound {
			result.AssertNotFound()
		} else {
			result.AssertServerError()
		}
	}
}

func TestUploadsRejectWrongCompletedBytesBeforePublishingAnyReference(t *testing.T) {
	document := make([]byte, partBytes+5)
	copy(document, "%PDF-1.7\n")
	copy(document[partBytes:], "%%EOF")
	for _, test := range []struct {
		contents []byte
		check    bool
	}{
		{document[:partBytes], false},
		{append(document, 'x'), false},
		{make([]byte, len(document)), false},
		{document, true},
	} {
		upload := multipartDocuments().PreviewURLUsing(func(*filament.Context, filament.UploadFile) (string, error) {
			t.Error("unexpected link for a rejected object")

			return "", nil
		})
		checked := false
		if test.check {
			upload.AcceptUsing(func(_ *filament.Context, contents []byte, mimeType string) (bool, error) {
				checked = bytes.Equal(contents, document) && mimeType == "application/pdf"

				return false, nil
			})
		}
		client := multipartClient(t, upload, func(response http.ResponseWriter, request *http.Request) {
			switch {
			case request.Method == http.MethodPost:
				_, _ = io.WriteString(response, `<CompleteMultipartUploadResult/>`)
			case request.URL.Query().Has("uploadId"):
				_, _ = io.WriteString(response, `<ListPartsResult>`+firstPart+lastPart+`</ListPartsResult>`)
			default:
				response.(http.Flusher).Flush()
				_, _ = response.Write(test.contents)
			}
		})
		ticket := client.WithHeader("X-Filament-Upload", "start").PostJSON(methodsURL, map[string]any{"component": "form.reference", "size": len(document)}).AssertOK().JSON[map[string]string]()
		ticket["component"] = "form.reference"
		client.WithHeader("X-Filament-Upload", "complete").PostJSON(methodsURL, ticket).AssertUnprocessable().AssertDontSee("tmp:")
		if checked != test.check {
			t.Error("expected the callback to inspect the entire PDF")
		}
	}
}
