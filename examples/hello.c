#include <stdio.h>
#include <stdlib.h>

#define MAX 100

typedef struct {
    int id;
    float score;
} Student;

struct Node { int data; struct Node *next; };

int factorial(int n) {
    if (n <= 1) return 1;
    return n * factorial(n - 1);
}

void swap(int *a, int *b) { int t = *a; *a = *b; *b = t; }

int main(void) {
    int n, i, sum = 0;
    int arr[5] = {5, 3, 8, 1, 9};
    Student s = {1, 90.5f};
    char name[32];
    printf("Enter a number: ");
    scanf("%d", &n);
    for (i = 1; i <= n; i++) {
        sum += i;
    }
    printf("Sum = %d, %d! = %d\n", sum, n, factorial(n));
    int x = 3, y = 4;
    swap(&x, &y);
    printf("x=%d y=%d\n", x, y);
    while (n > 0) { n--; if (n == 2) continue; if (n < 1) break; }
    do { sum--; } while (sum > 10);
    switch (x) { case 1: printf("one\n"); break; case 4: printf("four\n"); break; default: printf("other\n"); }
    int *p = (int *) malloc(sizeof(int) * 3);
    p[0] = (int)(2.5 * 2) + arr[1];
    free(p);
    printf("%d\n", x > y ? x : y);
    return 0;
}
