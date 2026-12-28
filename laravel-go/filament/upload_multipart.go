package filament

import (
	"crypto/rand"
	"errors"
	"net/http"
	"strings"
	"time"

	"github.com/aws/aws-sdk-go-v2/aws"
	awsconfig "github.com/aws/aws-sdk-go-v2/config"
	"github.com/aws/aws-sdk-go-v2/credentials"
	"github.com/aws/aws-sdk-go-v2/service/s3"
	"github.com/aws/aws-sdk-go-v2/service/s3/types"
	"github.com/aws/smithy-go"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/config"
	"go.laravel.com/date"
	"go.laravel.com/storage"
	"go.laravel.com/web"
)

func (u *Upload) startMultipart(ctx *Context, scope string, size int64) (*web.Response, error) {
	if size <= u.chunkBytes() {
		return localization.Abort(ctx, http.StatusUnprocessableEntity), nil
	}
	client, disk, err := u.multipartClient(ctx)
	if err != nil {
		return nil, err
	}
	// S3 fixes the content type at initiation, before we have bytes to inspect.
	contentType := "application/octet-stream"
	if len(u.accepted) == 1 {
		contentType = u.accepted[0]
	}
	key := temporaryDirectory + "/" + rand.Text()
	input := &s3.CreateMultipartUploadInput{
		Bucket: &disk.Bucket, Key: &key, ContentType: &contentType,
		ServerSideEncryption: types.ServerSideEncryption(disk.ServerSideEncryption),
		StorageClass:         types.StorageClass(disk.StorageClass),
	}
	if disk.KMSKeyID != "" {
		input.SSEKMSKeyId = &disk.KMSKeyID
	}
	if disk.BucketKeyEnabled {
		input.BucketKeyEnabled = aws.Bool(true)
	}
	started, err := client.CreateMultipartUpload(ctx, input)
	if err != nil {
		return nil, err
	}
	if strings.TrimSpace(aws.ToString(started.UploadId)) == "" {
		return nil, errors.New("missing S3 multipart upload ID")
	}
	ticket, err := u.seal(ctx, scope, "stage:", uploadToken{
		Key: key, UploadID: *started.UploadId, Size: size, ChunkBytes: u.chunkBytes(), Expires: date.Now(ctx).Add(time.Hour).Unix(),
	})
	if err != nil {
		return nil, err
	}

	return web.JSON(map[string]string{"ticket": ticket}), nil
}

func (u *Upload) multipart(ctx *Context) (*web.Response, error) {
	scope, err := u.scope(ctx)
	if err != nil {
		return nil, err
	}
	body, err := ctx.Request().JSON[struct {
		Ticket     string `json:"ticket"`
		PartNumber int32  `json:"partNumber"`
	}]()
	if err != nil || strings.TrimSpace(body.Ticket) == "" {
		return invalidUploadBody(ctx, err), nil
	}
	ticket, ok := u.open(ctx, scope, "stage:", body.Ticket)
	if !ok || ticket.UploadID == "" || ticket.ChunkBytes != u.chunkBytes() {
		return localization.Abort(ctx, http.StatusNotFound), nil
	}
	client, disk, err := u.multipartClient(ctx)
	if err != nil {
		return nil, err
	}
	bucket := &disk.Bucket

	switch ctx.Request().Header.Get("X-Filament-Upload") {
	case "sign-part":
		if body.PartNumber < 1 || int(body.PartNumber) > ticket.partCount() {
			return localization.Abort(ctx, http.StatusUnprocessableEntity), nil
		}
		remaining := time.Duration(ticket.Expires-date.Now(ctx).Unix()) * time.Second
		if remaining <= 0 {
			return localization.Abort(ctx, http.StatusNotFound), nil
		}
		signed, err := s3.NewPresignClient(client).PresignUploadPart(ctx, &s3.UploadPartInput{
			Bucket: bucket, Key: &ticket.Key, UploadId: &ticket.UploadID,
			PartNumber: &body.PartNumber, ContentLength: aws.Int64(ticket.partSize(body.PartNumber)),
		}, s3.WithPresignExpires(min(stagingLifetime, remaining)))
		if err != nil {
			return nil, err
		}

		return web.JSON(map[string]any{"url": signed.URL, "headers": uploadHeaders(signed.SignedHeader)}), nil
	case "abort":
		_, err := client.AbortMultipartUpload(ctx, &s3.AbortMultipartUploadInput{
			Bucket: bucket, Key: &ticket.Key, UploadId: &ticket.UploadID,
		})
		if err != nil {
			if multipartErrorCode(err) == "NoSuchUpload" {
				return localization.Abort(ctx, http.StatusNotFound), nil
			}

			return nil, err
		}

		return web.NoContent(), nil
	}

	// A lost response may leave a completed object but no upload ID. Only
	// that ticket's random private key can satisfy the same checks on retry.
	if err := ticket.complete(ctx, client, bucket); err != nil && multipartErrorCode(err) != "NoSuchUpload" {
		return nil, err
	}
	file := UploadFile{
		Disk: storage.Use(u.temporaryDisk), Path: ticket.Key, Size: ticket.Size,
		// Fall back to initiation if a provider omits `Last-Modified`.
		ExpiresAt: time.Unix(ticket.Expires, 0).Add(-time.Hour + u.expiresAfter).Truncate(time.Second),
	}
	if _, err := u.inspect(ctx, &file, false, nil); err != nil {
		return nil, err
	}

	return u.publish(ctx, scope, file)
}

func (t uploadToken) complete(ctx *Context, client *s3.Client, bucket *string) error {
	// The configured maximum fits one S3 page. A truncated listing could
	// conceal extra parts, so don't complete even if this page looks valid.
	listed, err := client.ListParts(ctx, &s3.ListPartsInput{
		Bucket: bucket, Key: &t.Key, UploadId: &t.UploadID, MaxParts: aws.Int32(maxUploadParts),
	})
	if err != nil {
		return err
	}
	if aws.ToBool(listed.IsTruncated) || len(listed.Parts) != t.partCount() {
		return web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-forms::uploads.errors.part_count"))
	}
	parts := make([]types.CompletedPart, len(listed.Parts))
	for index, part := range listed.Parts {
		number := int32(index + 1)
		if aws.ToInt32(part.PartNumber) != number || aws.ToInt64(part.Size) != t.partSize(number) || strings.TrimSpace(aws.ToString(part.ETag)) == "" {
			return web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-forms::uploads.errors.invalid_part"))
		}
		parts[index] = types.CompletedPart{PartNumber: part.PartNumber, ETag: part.ETag}
	}
	_, err = client.CompleteMultipartUpload(ctx, &s3.CompleteMultipartUploadInput{
		Bucket: bucket, Key: &t.Key, UploadId: &t.UploadID,
		MultipartUpload: &types.CompletedMultipartUpload{Parts: parts},
	})
	switch multipartErrorCode(err) {
	case "InvalidPart", "InvalidPartOrder", "EntityTooSmall":
		return &web.Error{Status: http.StatusUnprocessableEntity, Err: err}
	}

	return err
}

func (t uploadToken) partCount() int {
	return int((t.Size-1)/t.ChunkBytes + 1)
}

func (t uploadToken) partSize(number int32) int64 {
	return min(t.ChunkBytes, t.Size-int64(number-1)*t.ChunkBytes)
}

func multipartErrorCode(err error) string {
	if failure, ok := errors.AsType[smithy.APIError](err); ok {
		return failure.ErrorCode()
	}

	return ""
}

func (u *Upload) multipartClient(ctx *Context) (*s3.Client, *config.S3Disk, error) {
	disk := config.From(ctx).Filesystems.Disks[u.temporaryDisk].(config.S3Disk)
	options := []func(*awsconfig.LoadOptions) error{
		awsconfig.WithRegion(disk.Region), awsconfig.WithDefaultRegion("us-east-1"),
		// The browser supplies the body after signing. Don't sign a checksum
		// for the empty body of the presign request.
		awsconfig.WithRequestChecksumCalculation(aws.RequestChecksumCalculationWhenRequired),
	}
	if disk.Region == "" && disk.Endpoint == "" {
		options = append(options, awsconfig.WithEC2IMDSRegion())
	}
	if keys := disk.Credentials; keys.AccessKeyID != "" && keys.SecretAccessKey != "" {
		options = append(options, awsconfig.WithCredentialsProvider(credentials.NewStaticCredentialsProvider(keys.AccessKeyID, keys.SecretAccessKey, keys.SessionToken)))
	}
	configuration, err := awsconfig.LoadDefaultConfig(ctx, options...)
	if err != nil {
		return nil, nil, err
	}
	client := s3.NewFromConfig(configuration, func(options *s3.Options) {
		options.UsePathStyle = disk.PathStyle
		if disk.Endpoint != "" {
			options.BaseEndpoint = &disk.Endpoint
		}
	})

	return client, &disk, nil
}
