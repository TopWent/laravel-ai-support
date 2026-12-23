FROM golang:1.27 AS source
WORKDIR /src
COPY go.mod go.sum ./
RUN go mod download
COPY . .

FROM source AS test
CMD ["sh", "-c", "go vet ./... && go test -race -count=1 ./..."]

FROM source AS build
RUN CGO_ENABLED=0 go build -trimpath -ldflags="-s -w" -o /ingest .

FROM gcr.io/distroless/static-debian12:nonroot
COPY --from=build /ingest /ingest
ENTRYPOINT ["/ingest"]
