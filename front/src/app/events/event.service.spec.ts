import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { EventService } from './event.service';

describe('EventService', () => {
  it('télécharge le PDF du billet en blob sur la route protégée', () => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting()],
    });
    const http = TestBed.inject(HttpTestingController);
    let received: Blob | undefined;

    TestBed.inject(EventService)
      .downloadTicket('018f0000-0000-4000-8000-000000000000')
      .subscribe((blob) => (received = blob));

    const req = http.expectOne('/api/tickets/018f0000-0000-4000-8000-000000000000/pdf');
    expect(req.request.method).toBe('GET');
    expect(req.request.responseType).toBe('blob');
    req.flush(new Blob(['%PDF']));
    expect(received?.size).toBe(4);
  });
});
