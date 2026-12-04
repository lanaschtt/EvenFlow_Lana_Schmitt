import { HttpClient, HttpHeaders } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { map, Observable } from 'rxjs';

/** Forme d'un Event renvoyé par l'API (voir api/src/Entity/Event.php). */
export interface EventItem {
  id: number;
  title: string;
  description: string | null;
  startsAt: string;
  location: string;
  capacity: number;
  remainingPlaces: number;
  /** Prix d'une place en centimes d'euro, 0 si l'événement est gratuit. */
  priceCents: number;
}

/** Inscription de l'utilisateur connecté (voir api/src/Entity/Registration.php). */
export interface Registration {
  id: number;
  /** IRI de l'événement, par exemple « /api/events/3 ». */
  event: string;
  status: 'confirmed' | 'pending_payment' | 'paid';
  createdAt: string;
  /** Date limite de paiement (inscription en attente seulement). */
  expiresAt: string | null;
  /** Page de paiement Stripe Checkout (inscription en attente seulement). */
  checkoutUrl: string | null;
  /** Identifiant (UUID) du billet, une fois l'inscription confirmée. */
  ticketId: string | null;
}

/** Collection au format JSON-LD / Hydra renvoyée par API Platform. */
interface HydraCollection<T> {
  member: T[];
  totalItems: number;
}

const LD_JSON = new HttpHeaders({
  Accept: 'application/ld+json',
  'Content-Type': 'application/ld+json',
});

@Injectable({ providedIn: 'root' })
export class EventService {
  private readonly http = inject(HttpClient);

  list(): Observable<EventItem[]> {
    return this.http
      .get<HydraCollection<EventItem>>('/api/events', { headers: LD_JSON })
      .pipe(map((collection) => collection.member));
  }

  myRegistrations(): Observable<Registration[]> {
    return this.http
      .get<HydraCollection<Registration>>('/api/registrations', { headers: LD_JSON })
      .pipe(map((collection) => collection.member));
  }

  register(eventId: number): Observable<Registration> {
    return this.http.post<Registration>(
      '/api/registrations',
      { event: `/api/events/${eventId}` },
      { headers: LD_JSON },
    );
  }

  /** Télécharge le PDF du billet. Appel authentifié (JWT par l'intercepteur) : pas de lien direct. */
  downloadTicket(ticketId: string): Observable<Blob> {
    return this.http.get(`/api/tickets/${ticketId}/pdf`, { responseType: 'blob' });
  }

  cancel(registrationId: number): Observable<void> {
    return this.http.delete<void>(`/api/registrations/${registrationId}`);
  }
}
